<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Content;

use PDO;
use Utsuri\PortableCms\Conventional\I18n\Message;
use Utsuri\PortableCms\Conventional\Media\MariaDbMediaDeletion;
use Utsuri\PortableCms\Conventional\Media\MediaUse;
use Utsuri\PortableCms\Conventional\Media\RemovedMedia;

/**
 * What deleting an archived entry would do, shown before the editor confirms and checked again in
 * the deleting transaction. Its own files that nothing else uses are deleted with it; files used
 * elsewhere stay in the library, owned by the website (images) or by a record that uses them (videos).
 */
final readonly class RecordDeletionPlan
{
    /**
     * @param list<array{recordId: string, typeId: string}> $references Other records whose current or ready version points at it.
     * @param list<string> $deletes Its own files that nothing else uses.
     * @param array<string, list<MediaUse>> $keeps Its own files used elsewhere, with where.
     * @param list<string> $busy Files to delete that are being prepared or previewed right now.
     * @param int $uploads Unfinished uploads to it that deleting cancels.
     * @param bool $finishing An upload to it is being completed at this moment.
     * @param int $suggestions Writing-assistant requests about it, cancelled and forgotten.
     */
    public function __construct(
        public array $references = [],
        public array $deletes = [],
        public array $keeps = [],
        public array $busy = [],
        public int $uploads = 0,
        public bool $finishing = false,
        public int $suggestions = 0,
    ) {}

    /** Why the entry cannot be deleted now, or null. References come first: they need the editor. */
    public function blocked(): ?string
    {
        return match (true) {
            $this->references !== [] => 'references',
            $this->busy !== [] || $this->finishing => 'busy',
            default => null,
        };
    }
}

/** The private files to remove once the deleting transaction has committed. */
final readonly class RecordDeletion
{
    /**
     * @param list<RemovedMedia> $removed
     * @param list<string> $cancelledUploads
     */
    public function __construct(public RecordDeletionPlan $plan, public array $removed = [], public array $cancelledUploads = []) {}
}

interface RecordDeletionRepository
{
    public function deletionPlan(RecordSnapshot $record, \DateTimeImmutable $now): RecordDeletionPlan;

    public function deleteArchived(RecordSnapshot $record, string $actorId, string $auditId, \DateTimeImmutable $now): RecordDeletion|RecordConflict|ValidationFailure;
}

final class MariaDbRecordDeletion
{
    private const RASTER = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(private readonly PDO $pdo) {}

    public function plan(RecordSnapshot $record, \DateTimeImmutable $now): RecordDeletionPlan
    {
        $owned = $this->pdo->prepare('SELECT id FROM cms_media WHERE owner_record_id = :id ORDER BY id');
        $owned->execute(['id' => $record->id]);
        return $this->project($record->id, array_map('strval', $owned->fetchAll(PDO::FETCH_COLUMN)), $now);
    }

    public function delete(RecordSnapshot $record, string $actorId, string $auditId, \DateTimeImmutable $now): RecordDeletion|RecordConflict|ValidationFailure
    {
        $this->pdo->beginTransaction();
        try {
            $query = $this->pdo->prepare('SELECT r.current_revision_number, r.workflow_state, v.site_sequence FROM cms_records r JOIN cms_record_revisions v ON v.id = r.current_revision_id WHERE r.id = :id FOR UPDATE');
            $query->execute(['id' => $record->id]);
            $current = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($current)) {
                throw new RecordNotFound();
            }
            if ((int) $current['current_revision_number'] !== $record->revisionNumber || (int) $current['site_sequence'] !== $record->editSequence) {
                $fresh = (new MariaDbRecordRepository($this->pdo))->find($record->typeId, $record->id) ?? throw new RecordNotFound();
                $this->pdo->rollBack();
                return new RecordConflict($fresh);
            }
            $owned = $this->pdo->prepare('SELECT id FROM cms_media WHERE owner_record_id = :id ORDER BY id');
            $owned->execute(['id' => $record->id]);
            $media = new MariaDbMediaDeletion($this->pdo);
            $rows = $media->lock(array_map('strval', $owned->fetchAll(PDO::FETCH_COLUMN)));
            $plan = $this->project($record->id, array_keys($rows), $now);
            if ($current['workflow_state'] !== 'archived' || $plan->blocked() !== null) {
                $this->pdo->rollBack();
                return new ValidationFailure($record->body, ['_workflow' => new Message($current['workflow_state'] !== 'archived' ? 'workflow.delete_blocked' : 'record_delete.blocked.' . $plan->blocked())]);
            }
            $this->pdo->prepare('DELETE FROM cms_ai_jobs WHERE record_id = :id')->execute(['id' => $record->id]);
            $kept = [];
            foreach ($plan->keeps as $id => $uses) {
                $owner = in_array($rows[$id]['declared_type'], self::RASTER, true) ? null : self::user($uses);
                $this->pdo->prepare('UPDATE cms_media SET owner_record_id = :owner, metadata_revision = metadata_revision + 1, updated_at = :time WHERE id = :id')
                    ->execute(['owner' => $owner, 'time' => self::time($now), 'id' => $id]);
                $kept[$id] = $owner;
            }
            // Receipts of files that stay follow their file's owner and lose their retry scope.
            $this->pdo->prepare('UPDATE cms_media_upload_sessions s JOIN cms_media m ON m.id = s.media_id'
                . ' SET s.owner_record_id = m.owner_record_id, s.initial_record_revision = IF(m.owner_record_id IS NULL, NULL, COALESCE(s.initial_record_revision, 1)), s.active_client_key = NULL'
                . " WHERE s.owner_record_id = :id AND s.status = 'completed' AND (m.owner_record_id IS NULL OR m.owner_record_id <> :same)")
                ->execute(['id' => $record->id, 'same' => $record->id]);
            $deleted = array_intersect_key($rows, array_flip($plan->deletes));
            foreach ($deleted as $mediaId => $row) {
                $media->audit(md5($auditId . ':' . $mediaId), $actorId, $row, $record->id, $now);
            }
            $removed = $media->removeRows($deleted, $now);
            $leftover = $this->pdo->prepare('SELECT id FROM cms_media_upload_sessions WHERE owner_record_id = :id ORDER BY id');
            $leftover->execute(['id' => $record->id]);
            $cancelled = array_map('strval', $leftover->fetchAll(PDO::FETCH_COLUMN));
            $this->pdo->prepare('DELETE FROM cms_media_upload_sessions WHERE owner_record_id = :id')->execute(['id' => $record->id]);
            (new \Utsuri\PortableCms\Conventional\Database\MariaDbSiteSequence($this->pdo))->removal($record->typeId, $record->id, $record->revisionId, $record->revisionNumber, $now);
            foreach (["DELETE FROM cms_restore_authorship WHERE entity_kind = 'revision' AND entity_id IN (SELECT id FROM cms_record_revisions WHERE record_id = :id)",
                "DELETE FROM cms_restore_authorship WHERE entity_kind = 'record' AND entity_id = :id",
                'DELETE FROM cms_record_relationship_index WHERE record_id = :id', 'DELETE FROM cms_record_revisions WHERE record_id = :id', 'DELETE FROM cms_records WHERE id = :id'] as $sql) {
                $this->pdo->prepare($sql)->execute(['id' => $record->id]);
            }
            $this->pdo->prepare('INSERT INTO cms_audit_events (id, actor_user_id, event_type, metadata_json, occurred_at) VALUES (:id, :actor, :event, :metadata, :at)')->execute(['id' => $auditId, 'actor' => $actorId, 'event' => 'archived_record_deleted', 'metadata' => json_encode([
                'recordId' => $record->id, 'typeId' => $record->typeId, 'revisionId' => $record->revisionId, 'revisionNumber' => $record->revisionNumber,
                'deletedMediaIds' => array_keys($deleted), 'keptMedia' => array_map(static fn(string $id, ?string $owner): array => ['mediaId' => $id, 'ownerRecordId' => $owner], array_keys($kept), array_values($kept)),
                'cancelledUploads' => count($cancelled), 'assistanceRequests' => $plan->suggestions,
            ], JSON_THROW_ON_ERROR), 'at' => self::time($now)]);
            $this->pdo->commit();
            return new RecordDeletion($plan, $removed, $cancelled);
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    /** @param list<string> $owned */
    private function project(string $recordId, array $owned, \DateTimeImmutable $now): RecordDeletionPlan
    {
        $references = $this->pdo->prepare('SELECT DISTINCT i.record_id, r.type_id FROM cms_record_relationship_index i JOIN cms_records r ON r.id = i.record_id WHERE i.target_record_id = :id AND i.record_id <> :self ORDER BY i.record_id LIMIT 50');
        $references->execute(['id' => $recordId, 'self' => $recordId]);
        $media = new MariaDbMediaDeletion($this->pdo);
        $uses = $media->uses($owned, $recordId);
        $keeps = array_filter($uses, static fn(array $list): bool => $list !== []);
        $deletes = array_values(array_diff($owned, array_keys($keeps)));
        $uploads = $this->pdo->prepare("SELECT status, expires_at > :time AS live FROM cms_media_upload_sessions WHERE owner_record_id = :id AND status IN ('uploading', 'completing')");
        $uploads->execute(['id' => $recordId, 'time' => self::time($now)]);
        $open = $uploads->fetchAll(PDO::FETCH_ASSOC);
        $suggestions = $this->pdo->prepare('SELECT COUNT(*) FROM cms_ai_jobs WHERE record_id = :id');
        $suggestions->execute(['id' => $recordId]);
        return new RecordDeletionPlan(
            array_map(static fn(array $row): array => ['recordId' => (string) $row['record_id'], 'typeId' => (string) $row['type_id']], $references->fetchAll(PDO::FETCH_ASSOC)),
            $deletes,
            $keeps,
            $media->busy($deletes, $now),
            count($open),
            array_filter($open, static fn(array $row): bool => $row['status'] === 'completing' && (int) $row['live'] === 1) !== [],
            (int) $suggestions->fetchColumn(),
        );
    }

    /**
     * A video must belong to a record, so one that another record uses passes to the first of them.
     * @param list<MediaUse> $uses
     */
    private static function user(array $uses): string
    {
        foreach ($uses as $use) {
            if ($use->recordId !== null) {
                return $use->recordId;
            }
        }
        throw new \LogicException('A used video must have a record that uses it');
    }

    private static function time(\DateTimeImmutable $now): string
    {
        return $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
