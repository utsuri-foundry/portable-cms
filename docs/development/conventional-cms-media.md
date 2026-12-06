# Upload and manage media

Upload images or prepared videos through the media library or a record's media
field. Originals remain private. The worker verifies and prepares files before
they can appear in a published website.

## Upload an image

1. Choose a file within the field and host limits. Raster uploads accept JPEG,
   PNG or WebP up to 40 MiB, 25 million pixels and 20,000 pixels on either axis.
2. Let the upload complete. Reselecting the same file can resume missing parts.
3. Add an alternative description, or explicitly mark a decorative image.
4. Wait for processing, then select the prepared image in the relevant field.
5. Keep the record and inspect a preview. Uploading alone does not select an
   image, save the record or publish it.

For worker setup, interruption handling and API details, see
[media processing](media-processing.md). Profile authors can use the
[rendering helpers](profile-media.md).

## Scheduled worker budget

On `cron_only` hosts, schedule `tools/conventional-media-worker.php` through the
host's actual Cron PHP binary. Each pass attempts a runnable preview job first,
so queued exact previews and coming-soon holding builds receive a slot even
while uploads keep the media queue busy. With the default `--max-jobs=3`, a busy
pass runs one preview and up to two media jobs. With `--max-jobs=1`, a runnable
preview takes the sole slot. If either lane is empty, the other can use the
remaining slots. Failed attempts count toward the same total job cap.

Both lanes and publication batches share `--max-seconds`; a new job or batch
starts only before that deadline. A job already started finishes under its own
processing limits. Setup or a slow job can exhaust the pass, so this is a claim
ordering guarantee, not a build completion deadline. Delayed retries and jobs
leased by another worker wait until eligible. Web requests on `cron_only` hosts
only queue work; other hosts also prepare media in web requests, as
[media processing](media-processing.md#requests-that-wake-work-after-the-response)
describes, and Cron recovers whatever they leave.

The private `worker-heartbeat.json` records `mediaProcessed`, `mediaCompleted`,
`mediaFailed`, `previewProcessed`, `previewCompleted` and `previewFailed`.
`mediaQueued` and `previewQueued` count waiting jobs after the two lanes run,
including delayed retries, excluding running jobs and exhausted attempts.
These are observations, not reservations against concurrent workers. Existing
`processed`, `completed` and `failed` fields remain media-only, as do the elapsed
and per-job memory measurements in heartbeat v2. `intervalSeconds` is the time
since the previous pass finished, or null on the first pass. Whenever the
scheduled worker is the one to prepare a file, the administration uses it and
`completedAt` to tell editors when the file will be ready. For qualification and recovery,
see [media processing](media-processing.md#cron-recovery-acceptance).

## Describing uploaded images

Native library uploads lead directly to one description form for the accepted
images, even while derivative processing is queued; with scripts, the
Mediateca's upload opens a description card under its form for each image it
sends. On a record page, an image
in a field is described in its row: the row's missing-description line opens the
image's card there at any time, and opens it by itself right after an upload;
without scripts the line links to the image's page, which leads back to the
record. The card's separate form saves descriptions without submitting or
replacing unsaved record content. A record's library upload, offered when no
field takes uploads, shows the same cards for the images it uploaded. Ready
thumbnails appear after normal processing. Images are still selected in content
through the ordinary picker.
Description requests have a fifteen-second bound. A failed request retains the
entered text; a retry checks the library revision again, including after a save
completed on the server but its response was lost.

In the library, tick up to eight images and choose **Describe selected** to edit
their descriptions, captions, credits and decorative flags on one page. Every
active site language has its own inputs, headed by the language's name, with
caption and credit folded until they hold text. Empty fields use the existing
authored default-language fallback; text in languages currently off is retained.
The library's **Need a description** filter lists the ready images that still
lack a description in some website language and shows their count; files still
being prepared, and files that failed, are not counted until they are ready.
An image that only decorative video fields use is neither counted nor asked for.
The decorative flag applies to the image across languages, as in media details.
Names and focal points stay unchanged.

All saves use the existing `MediaText` validator and `MediaLibrary` metadata
revision/audit transaction. Each image commits independently: a stale image is
reported as conflicting and its submitted text remains visible, while other valid
images can save. Review current library details before retrying a conflict.
Invalid text remains escaped and editable. Missing alternatives can be saved for
later; the upload controls, selected media field and library flag them using the
same fallback/decorative rules as publishing. A warning does not invent a title
or change publication validation.

The batch is bounded to eight image IDs, at most sixteen site languages, and the
ordinary 500-character bound per alternative, caption and credit. The native
description endpoint alone allows a 2.5 MiB form body to accommodate the worst
case of URL-encoded Unicode within those bounds. A final form marker rejects
truncated submissions before any metadata writes. Video originals use their
existing detail controls; separate image posters can be described here.

## Image focal points

On a media item page (Content → Media → the image), mark the important point that should stay visible when a renderer crops the image to fill a box. The centre is the default. Horizontal percentages run from the left (0) to the right (100); vertical percentages run from the top (0) to the bottom (100). The point is measured on the processed, orientation-corrected image. Whole percentages keep the stored contract bounded and portable.

With scripts available, point on the full image or use its arrow keys (Home centres it). The square example crop beside the image shows what a tight crop keeps. The percentage fields, folded under "As numbers", remain the native keyboard and no-script path; without scripts the marker and crop update after Save. "Reset to centre when saving" clears the selection to 50/50. Names, descriptions and the point save together under the same metadata revision. A conflict preserves the submitted values; review them before saving against the latest revision.

Changes affect the next exact preview and approved publication wherever the image is used. Existing frozen previews and publications keep their previous position. Focal edits do not change originals, derivatives or processor recipes and do not enqueue image work. They apply to images, not prepared video. The point does not create a separate art-directed crop, detect faces or change which image is selected.

Migration `0016-media-focal-point.sql` adds bounded centre-default coordinates to media. The normalized export and snapshot v1 contracts accept optional `focalPoint: {x, y}`; legacy absence restores the centre, while metadata revisions remain preserved. Renderer use is documented in [static profile authoring](profile-media.md#image-focal-points).

## Website ownership

In **Content → Media**, open **Upload** and choose **The website** under
"Belongs to" to upload JPEG, PNG or WebP images, and prepared MP4 or WebM videos
where the profile declares `preencoded_video`, independently of any collection
entry. Website settings also offer a
native upload beside the website icon and both administration logo pickers.
These uploads preserve pending settings and do not save or select an image.
After the normal worker prepares it, search the picker, choose it and save the
settings. Stale settings submissions refuse uploads before accepting bytes.

Website images appear in the same library searches and image pickers as other
images, including content fields and singleton pages. Ownership does not publish
an image. Originals and library derivatives remain private; publication copies
only assets selected by the compiled site. Before sign-in, only the currently
resolved administration logo derivatives use the existing anonymous logo route.

Existing record-owned images, videos and selections keep working unchanged. To
retain one independently, an administrator opens its prepared image or video
details and chooses **Keep for website**. This one-way action keeps its ID,
checksums, files, descriptions and selections, checks the metadata revision and
records an audit event. Pending name, description and focal-point edits remain
visible for a separate save. It removes the former record dependency from the
media and its completed upload receipts. A video is offered it for the same
reason as an image: a clip one entry uploaded often serves other pages, and
keeping it for the website lets it outlive that entry without another entry
being made its owner. Deleting an archived record does the same for its files
that are still used elsewhere (see [deleting media](#deleting-media)). It offers
no general move between records.

Migration `0026-website-owned-images.sql` makes `owner_record_id` nullable in media,
upload sessions and import checkpoints. A null owner means the website; no
placeholder record is created. Website upload sessions also have a null initial
record revision. Existing nonnull IDs retain their meaning. Migration
`0034-website-owned-videos.sql` (engine 0.20.0) widens the database constraints
from raster images to raster images and MP4/WebM videos; every other ownership
rule (record owners, the null revision of a website upload) is unchanged.
Export, restore, PHP-only database backup and the upgrade backup preserve this
scope and checksum-addressed originals and prepared files. Existing-installation
import plans a website video for the website and blocks it with
`prepared_video_import_not_supported`, as it blocks every prepared video.

### Website videos

A website video is uploaded under the installation's video upload policy: the
`preencoded_video` capability, MP4 or WebM, and a size up to the qualified host
ceiling and the greatest `maximumBytes` of any video field in the profile (a
video larger than every field allows could serve nowhere). A profile without
video fields offers the website no videos. In the Mediateca, with scripts, the
upload goes in the same resumable 5 MiB parts as a field upload
(`POST /api/media-uploads`, which names no record and expects no revision, then
the ordinary part and completion routes); the native form remains the fallback
under the native per-file ceiling. Each file is a card at the top of the
library's first page with its progress, then its preparation state ("Being
prepared…", ready or failed), learnt from `/media/status` as field rows learn
it; a ready video's card shows its cached frame or a play sign, and its length.
The library has no field, so no first-frame poster is made there: a field that
needs a poster asks for one when the video is chosen, as for any library video.

Every video field offers a website video in its **Choose from library** list,
one activation as for images. The field's own limits decide: a video longer,
wider, higher, larger or with sound where the field allows none is listed but
not offered, with the measured value and the field's plain message, and saving,
publishing, freezing and restoring still check each field's limits. Listing the
refusal rather than hiding the file tells the editor why a known clip is
missing from a choice.

## Deleting media

A file can be deleted when nothing uses it. It is used while the current or
ready version of any record holds it in any field (media lists, video and
Vimeo posters, compositions, groups and blocks included), or while Website
settings select it as the icon, an administration logo or a previous icon kept
by an identity upgrade. The default sharing image is a field of the settings
record, so it counts like any other field. Older revisions do not count. The
rule lives once, in `MariaDbMediaDeletion::uses()`, and both deletion paths
check it again inside their transaction, after locking the site sequence that
every revision write holds, the Website settings rows and the files.

A file is busy, and kept for now, while its preparation job runs under a live
lease or a preview waiting to be built includes it. Queued jobs of a deleted
file are removed with it.

On a media item page, a file nothing uses has a quiet **Delete file**
disclosure whose button deletes it; a used file lists its records and settings
as links instead. In the library, every card can be ticked and **Delete
selected** (up to one page of twenty) opens a review of what goes and what
stays, with one button. Both work without scripts and are open to every
editorial account.

Deleting removes the database row, its derivatives and widths, its upload
receipts and jobs in one transaction with a `media_deleted` audit event per
file, then removes the private original, prepared files, cached video frame
and leftover upload parts. Copies inside exact previews and published releases
stay, so rollback keeps working. An older revision that chose the file keeps
its identity unchanged; export, backup and restore accept it, and only the
current and ready versions must still find their files. Content-import
checkpoints are private provenance and are left as they are.

Deleting an archived collection entry deletes its own files that nothing else
uses with it. Its own files used elsewhere stay and become owned by the
website, as **Keep for website** would make them, images and videos alike; their
upload receipts follow. Until engine 0.20.0 a video passed to the first record
that used it, because the website could not own one; that made an entry the
owner of a file it had only chosen, and the next deletion moved it again. Unfinished uploads to the entry are cancelled and their parts removed;
one being completed at that moment, or a file of the entry being prepared or
previewed, makes the editor try again in a moment. Writing-assistant requests
about the entry are deleted; a request already with the provider finishes
without a row to write to. Pages whose current or ready version points to the
entry are named with links and stop the deletion until the reference is
removed. No migration is needed.

## Responsive image widths

Raster delivery has four maximum widths: 480, 960, 1600 and 2400 pixels,
quality-78 WebP with the existing first-frame, auto-orientation, sRGB and metadata
stripping recipe. The default `960-webp` remains compatible: a smaller original
retains its own width. Extra targets greater than the oriented original width
are skipped. No image is upscaled. Originals remain private and immutable.

Each extra width is one leased `media_image_width` job, using the unchanged
25-million-pixel/20,000-pixel source limits, single-thread ImageMagick resource
limits and 45-second image-work budget. A worker invocation still starts at most
ten jobs and honors its elapsed-time budget between jobs. Additional widths
increase the number of jobs and retained files, rather than the per-job decode
envelope. Qualification should exercise every width with the actual host's
cron binary and retain its heartbeat memory/time measurements; results for one width do not certify the latency of other widths.

### Backfill and recovery

Each Imagick-capable worker wake discovers at most eight missing widths. Stable
media/width job IDs prevent duplicate work. Upgraded and restored images can
therefore acquire widths without a migration or bulk script.

- An absent processor queues no backfill.
- Ready images stay ready; their default 960-pixel bytes are never replaced.
- Interrupted file commits may be verified and reused after lease expiry.
- Terminal failures remain visible and do not restart on every wake.
- Original preparation takes priority, so backfill cannot delay a new upload.

The separate job type prevents an older engine from claiming an unknown recipe
after rollback. It can still prepare originals; width jobs wait for a capable
engine.

New exact previews freeze all currently committed widths and their dimensions,
sizes and checksums. Pending targets are absent. Legacy/saved snapshots retain
their original projection, so backfill cannot change old preview bytes.
Profiles use `ResponsiveImage::attributes($media, $route, $sizes)` to obtain
escaped `srcset` and `sizes` attributes, keeping an ordinary `src`, dimensions
and authored alternative text. Its candidates are sorted by actual width and
use mount-independent artifact URLs. See [profile authoring](profile-authoring.md).
Publication includes every frozen width of selected media; unselected media and
private originals stay outside the static artifact. Normalized exports retain
originals as the portable source and include available derivative provenance
and bytes. Restore preserves those files; missing widths are regenerated by
the destination's qualified worker from originals.

Use the [profile media helpers](profile-media.md#responsive-images) to select
widths for the layout. Qualify processing and total storage for the real site;
fictional fixture budgets are not production capacity guarantees.

## Prepared video and separate posters

A profile declares `preencoded_video` as an optional or required capability.
Qualified hosts then accept prepared MP4 or WebM through the same native and
resumable upload boundary, with eight files per native/enhanced batch. Images
retain their 40 MiB ceiling. Videos default to 40 MiB and can reach 256 MiB
(268,435,456 bytes) on explicitly qualified hosts. A 64-bit PHP runtime and native random-access
file, checksum and copy operations are required. The environment report exposes
processor availability and the upload limit; absent support disables the file
choices and rejects video intent before a job exists.

`VideoMetadata` is a pure bounded random-access container inspector. It reads at
most 2 MiB of metadata and visits at most 4096 boxes/elements, skipping sample
payloads. MP4 accepts a self-contained, nonfragmented H.264 `avc1`/`avc3` video
track with optional `mp4a` audio; WebM accepts VP8/VP9 with optional Opus/Vorbis.
Each file requires one video track, declared finite duration up to two hours,
positive geometry up to 4096 pixels on either axis and 8,847,360 pixels total.
Encrypted tracks, external MP4 data references, unsupported codecs, truncated
structures and missing metadata fail closed. WebM segment size may be unknown;
other element sizes must be finite. Live/fragmented streams and transcoding are
outside this contract. Inspection qualifies container metadata; it does not
decode every compressed sample or promise support for every browser codec profile.
The parser follows the [WebM container guidelines](https://www.webmproject.org/docs/container/)
and [ISO BMFF structure](https://www.w3.org/TR/mse-byte-stream-format-isobmff/).

Upload completion validates the container before queuing. The leased worker
rechecks source size, checksum and metadata and copies the exact prepared bytes
into `prepared-video` recipe version 1. No shell, external decoder or image engine
receives video input. The immutable derivative records dimensions, codec and
duration. Disk failures use the existing bounded retry and lease protocol;
unsupported containers are terminal failures.

A `video_reference` retains exactly `mediaId` and `posterId`, naming a ready
prepared video and a distinct ready raster image. The field shows the two as
named rows with a link to each media page and offers what is missing: an upload
and the native library search and paging, first for the video, then for the
poster. A field upload puts the first video that meets the field's limits in the
field and the first image as its poster; a refused video stays in the library
and the poster sent with it does not join the field.

With scripts, the browser reads a chosen video from a local object URL before
uploading it. Administration pages therefore allow `media-src 'self' blob:`;
same-origin frames keep `media-src 'self'`. The browser refuses a clip longer,
wider or higher than the field allows, in the same words as the server, and when
the field has no poster it draws the first frame at full size into a JPEG named
after the video (`name-poster.jpg`) and uploads it in the same batch as an
ordinary image. A browser that cannot decode the clip skips both steps; the
server's checks still apply and the poster stays a manual choice.
Editors never enter identities or JSON. Uploading adds files to the shared library, while selection remains an
ordinary revisioned record save. Localized and group video references use the
same domain contract, and validation/conflict responses retain both choices.
Profile field `maximumBytes` may tighten the global video ceiling.
Upload creation uses the greatest video field allowance on the owning record
type; selection, frozen compilation and restore enforce each field's own limit.
The committed reference profile deliberately retains its 40 MiB field allowance.
An installed trailer profile must explicitly allow the larger size.

### Qualifying larger trailers

`videoUploads` is absent or `null` on existing installations. The private runtime
configuration accepts exactly these three integer values after qualification:

```json
{
  "maximumBytes": 268435456,
  "requestTimeoutSeconds": 180,
  "verifiedCompletionSeconds": 60
}
```

These numbers illustrate the shape; they are not evidence for a customer host.
Keep larger uploads unavailable to editors while qualifying a staging installation
with the same web/CLI PHP settings, account quota, filesystem and web-server/proxy
timeouts as production. Provision the intended profile allowance and provisional
private configuration there, then upload a prepared file of `maximumBytes` through
the real web endpoint. Interrupt and resume it, complete assembly, run the actual
leased preparation worker, create an exact preview, approve its staged publication
and play opening and end ranges of the static trailer. Exercise the intended
complete site's final verification as well as its asset-copy batches.
Repeat after cold filesystem reads. Record the slowest elapsed time across
assembly, preparation, publication batches and final verification, rounded up
to whole seconds, as `verifiedCompletionSeconds`.
Each must finish within half the configured request budget; reduce the size or
decline qualification if the staging trial fails. Keep the trial record with the
operator's host qualification evidence, then install its reviewed configuration.

The finite request budget is 30–180 seconds and must fit the effective PHP
execution/input limits and the independently verified server/proxy timeout.
Zero PHP time limits mean unlimited; input `-1` inherits the execution limit.
The resumable session still lasts 24 hours from creation and uses exact 5 MiB
parts. Network transfer spans many requests, so the whole upload need not finish
in 180 seconds. Assembly checks its injected clock between 1 MiB reads, removes
partial temporary output on timeout, and retains the parts for a completion retry.
Qualification must also prove each part request fits the host's ingress timeout
at the supported connection speed. An interrupted browser resumes using the same
client upload ID in the same browser tab/session.

Qualification requires at least 64 MiB PHP memory, PHP multipart upload capacity
of 5 MiB, POST capacity of 6 MiB, and private filesystem space for four copies of
the selected ceiling plus 64 MiB reserve. At 256 MiB this is 1,088 MiB. Check the
account quota as well as filesystem free space. Upload creation rechecks the
four-copy reserve, every part checks space for its bounded write, and completion
requires space for three further copies because the parts already occupy one.
An unavailable fact or regressed limit returns the video ceiling to 40 MiB;
actual insufficient storage still refuses even a smaller upload. This is a
per-upload reserve, not a global reservation against concurrent uploads; ordinary
disk errors retain the existing retry behavior.

`media.preencodedVideo` in both environment reports exposes `maxBytes`, `reasons`,
`nativeMaxBytes`, the request budget, part size and session lifetime. Missing
qualification is explicit, and the web/CLI comparison flags differing ceilings
or reasons. Use the lower qualified ceiling and slower measured completion time
across the two SAPIs. The runtime rechecks local PHP limits and free space at
construction; an acknowledged session keeps its original size contract while
storage, expiry and effective timeout checks continue to apply. Its own stored
parts may lower the ceiling for new sessions without preventing its resumption.
The browser remembers the server acknowledgement separately from the client ID,
so preflight still permits that file's resume while rejecting fresh oversize files.

The record editor displays the effective profile/host ceiling and rejects an
oversize selection before a request. Native forms retain PHP's smaller multipart
file and total POST bounds, displayed separately; use the record editor's enhanced
resumable uploader for larger trailers. Eight selected files do not each receive
the full POST allowance. No transcoding or codec/geometry relaxation accompanies
the larger ceiling.

Private layout previews serve only the checksum-verified delivery derivative
through authenticated `/media/{id}/video`, including single forward byte ranges;
library and exact/shared preview responses verify and stream the same open file
descriptor in bounded chunks rather than buffering the complete video. Public
Apache delivery also serves large byte ranges directly from the static artifact.
Image thumbnail routes cannot return videos or originals. Exact previews freeze
both selections and ready delivery facts, and the ordinary static compiler emits
native `<video controls preload="none">` with a separate poster and immutable
relative source URL. Public playback uses static files only. Normalized exports
retain original/derivative checksums, recipe provenance and both selections;
restore validates container facts and geometry before committing any bytes.

`tests/php/video-test.php` covers real tiny MP4/WebM files, bounded and hostile
metadata, capability absence, idempotent upload, native controls, wrong-kind
references, private ranges, byte tampering and symlink refusal. The MariaDB
export/restore journey runs both formats through real leased preparation, retains
both checksum inventories and recompiles the MP4/poster composition byte for byte.
`tests/browser/video-journey.mjs` exercises uploads and video/poster choices with
page scripts disabled, native private playback, validation recovery, enhanced
resumable upload, revision conflicts and a 360-pixel layout.
`tests/php/trailer-upload-test.php` generates a sparse 250 MiB valid MP4 fixture
with an opaque `free` box, resumes after a one-hour interruption, prepares exact
bytes, restores the normalized original/derivative inventory, streams full/range
responses and checks peak memory growth under 16 MiB.
It also proves missing/regressed qualification, profile and image caps, disk
refusal, assembly timeout and retry. The Apache integration compiles that large
fixture with an explicitly wider test profile and verifies opening, tail and
unsatisfiable ranges over HTTP. Generated payloads are temporary, never committed.

## Per-field prepared-video limits

Engine 0.4.0 adds optional `video_reference.settings.maximumDurationSeconds`
(integer 1–7200), `maximumWidth` and `maximumHeight` (each integer 1–4096),
and `sound` (`allowed`, the default, or `none`). They supplement the existing
required `posterRequired: true` and `maximumBytes`. Omitted settings preserve
older profiles' meaning and the global container/host bounds still apply.
Profile schemas v1, v2 and v3 and the installed package loader check these settings.

For example, a decorative loop may declare the following reviewed field. Profiles
using the new settings must require engine 0.4.0 or later:

```json
{
  "id": "decorativeLoop",
  "label": "Decorative loop",
  "type": "video_reference",
  "localized": false,
  "requiredOnDraft": false,
  "requiredOnPublish": false,
  "settings": {
    "posterRequired": true,
    "maximumBytes": 10485760,
    "maximumDurationSeconds": 15,
    "maximumWidth": 1920,
    "maximumHeight": 1080,
    "sound": "none"
  }
}
```

`none` means no audio track, including a silent or muted audio track. MP4 AAC
(`mp4a`) and WebM Opus/Vorbis tracks are recognized by the bounded PHP inspector.
No transcoding, trimming, muting or resizing is performed. The editor shows the
field's limits in the selected interface language and disables unsuitable library
choices with their measured value and the allowed maximum, or the sound rule.
Native forms retain a previously selected unsuitable clip until the editor changes
it, so it is rejected visibly instead of silently cleared.

A saved collection's video-field upload reports a failed rule as soon as the
completed original has been inspected, beside the field. The upload remains in
the library for other fields; choose it after normal preparation. The owning record's greatest
video byte allowance and the qualified host ceiling still govern upload admission.
The native per-file ceiling remains 40 MiB. A field's narrower byte allowance is
also enforced on selection/save, and does not discard a valid library upload.

`VideoLimits` owns the shared rules for save, Publish, frozen graphs, restore and
existing-installation import. Preview freezing inspects checksum-verified video
bytes and exposes `FrozenMedia::durationMilliseconds` and `FrozenMedia::hasAudio`
to reviewed renderers. Snapshot v1 accepts the two optional fields together;
legacy absence means unknown. New prepared recipes persist `hasAudio` alongside
`durationMilliseconds` and codec. Ready legacy recipes missing audio metadata
are inspected from private prepared bytes on demand; they never imply silence.
The compiler and restore also verify claimed video metadata against actual bytes.

Restore checks every historical revision, including grouped and block video
references, and refuses incompatible clips rather than discarding references.
Existing-installation import checks its current-content projection from verified
original bytes before its existing image-only media boundary: prepared-video
import is still unsupported, even for clips that meet every field rule.

Tightening any video field setting is content-affecting. The upgrade dry run
identifies the affected record type/records and requires a declared content
migration. Review affected clips before applying a profile upgrade; these settings
do not rewrite historical content or transform media.

## Decorative video fields

Engine 0.18.0 adds the optional boolean `video_reference.settings.decorative`
(default `false`) to profile schemas v1, v2 and v3 and the package loader. Set it
on a video field whose video and poster are moving decoration over imagery the
record already describes, such as a silent home loop over the record's main
image. Accessible practice gives decorative imagery an empty alternative, so the
field asks for no description:

```json
{
  "id": "homeLoop",
  "label": "Home loop",
  "type": "video_reference",
  "localized": false,
  "requiredOnDraft": false,
  "requiredOnPublish": false,
  "settings": {
    "posterRequired": true,
    "maximumBytes": 6291456,
    "sound": "none",
    "decorative": true
  }
}
```

Whether an image needs a description is decided per use, never written into the
file: `FieldDefinition::describesMedia()` is false for a decorative video field
(and for the website icon), and only that use is exempt. The same image chosen
in another field, or as another field's poster, still needs its own description
before that record is published, and its `MediaText` (including its own
decorative flag) is never changed by the field. In practice:

- The editor draws no description line or card for the field's video, poster or
  first frame, and an upload into it opens none.
- Publish (`RecordWorkflowService`) skips the description check for files held
  by a decorative field, also inside a group, and keeps it for every other field.
- The Media library counts an image as needing a description unless every use
  it has is a top-level decorative field; an unused image still counts, and a
  decorative field inside a group counts as its group, which asks.
- `FrozenSnapshot::$decorativeMedia` lists the files held by decorative fields
  of the records the build renders. Publication validation accepts `alt=""` on
  an `<img>` of one of these files, whatever its own description; any other
  alternative must still be its authored text.

Renderers draw a decorative field's video without controls, muted, and hidden
from assistive technology (`aria-hidden="true"`), and a poster drawn as an
image with `alt=""`, whatever the file's own text, because the record's own
image carries the description. Profiles using the setting require engine 0.18.0
or later (`compatibility.engine.minimum`).
## Administration video previews

Engine 0.5.1 uses visual cards for both video and separate poster choices. Native
selection buttons redisplay the unsaved form; the browser island updates the
same hidden identities and player immediately. Neither action saves a revision.
Record players have native controls, a filename label, `muted`, `preload="none"`
and the chosen image as `poster`. Browsing candidates never loads video bytes.
The media detail player uses `preload="metadata"` and shows duration, dimensions,
size, codec and records that use the clip. No player autoplays.

Ready library videos show a Video marker and duration, with a neutral video icon
until a frame exists. Preparing and failed assets retain their status markers.
On library pages the browser decodes visible missing frames sequentially, without
playing the clips, and captures a WebP no larger than 320 pixels on its longest
edge or 64 KiB. Existing clips are handled the same way; unsupported browser
codecs, disabled JavaScript and capture failures retain the neutral fallback.
A manually played field or loaded detail player can also supply a frame.
There is no server video decoding and no captured preview frame becomes an
authored poster; the first-frame poster of a field upload is a separate
full-size image uploaded like any other. Redundant thumbnails have empty
alternative text.

`POST /media/{id}/video-frame` requires an authenticated editorial session,
same-origin request and CSRF token. It checks the prepared source checksum,
bounded WebP bytes and expected scaled dimensions. The first valid frame wins;
repeated captures are idempotent. Atomic private files live under
`media/video-frames/{id}-{source-checksum}.webp`, outside canonical derivatives.
Authenticated thumbnail delivery serves the cached image. These disposable hints
are excluded from export, restore and frozen/public artifacts and need no backup;
a restored installation regenerates them on later library visits. Cache loss
does not change content, authored posters or media revisions.
