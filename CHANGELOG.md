# Engine changelog

Engine versions come from `ProfileManifest::ENGINE_VERSION`. See the
[release policy](docs/development/engine-releases.md) for bump rules and checks.
This changelog starts at the first version that covers the changes accumulated
after 0.1.2; older commits are not assigned invented release versions.

## 0.20.0

The website owns videos as it owns images.

- Mediateca: **The website** under "Belongs to" takes prepared MP4 and WebM
  videos as well as images, under the installation's video upload policy: the
  `preencoded_video` capability and a size up to the qualified host ceiling and
  the greatest `maximumBytes` of any video field in the profile (a profile with
  no video field offers the website none). The rule line says both allowances.
  With scripts the files go in the same resumable 5 MiB parts as a field upload;
  each is a card at the top of the library's first page with its progress, then
  "Being prepared…", then ready or failed, learnt by itself as a field's rows
  learn it; uploaded images open their description cards under the form. The
  native form remains the fallback. The library has no field, so no first-frame
  poster is made there.
- Library cards of ready videos show their length over the frame (or the play
  sign until the browser has drawn a frame), and nothing else.
- Video fields: a website video is offered in **Choose from library** like any
  other, one activation. A video that breaks the field's duration, size,
  dimension or sound rule is listed with the measured value and the field's
  plain message, not offered; save, Publish, freezing and restore still check
  each field's limits.
- **Keep for website** applies to prepared videos as to prepared images
  (administrators, same revision check and audit). Deleting an archived entry
  now passes its files used elsewhere to the website, videos included, with
  their upload receipts; a video no longer passes to the first record that uses
  it. A website video nothing uses is deleted like an image, with its prepared
  file and cached frame; a used one lists its pages.
- The refusal of a video for the website (`media.upload.video_elsewhere`, since
  0.15.13) is gone.
- API: `POST /api/media-uploads` creates a website upload (the record upload's
  body without `expectedRevision`); parts, completion and status are the
  existing routes. `/media/status` answers a ready video's `kind` and
  `duration`.
- Migration `0034-website-owned-videos`: the website-ownership check
  constraints of media and upload sessions take `video/mp4` and `video/webm`
  besides raster images. Every other ownership rule is unchanged.
- Export, restore and backups: no schema or `formatVersion` change. Normalized
  exports (v1 and v2) accept a null owner for MP4 and WebM media; an export
  holding a website video needs engine 0.20.0 or later to restore. Frozen
  snapshots and previews carry website videos with their measured duration and
  sound. The PHP database backup and the upgrade backup (write-once media
  referenced by inventory) carry them like any file. Existing-installation
  import plans a website video for the website and blocks it with
  `prepared_video_import_not_supported`, as every prepared video.
- Interface messages: `media.upload.video_elsewhere` and
  `website_media.image_required` are removed; `website_media.prepared_required`
  is new; `media.upload.rule_video` now takes `{images}` and `{videos}`;
  `website_media.keep_help` speaks of a file.
## 0.19.0

Tags and other taxonomy terms are found, reused and created in the record's own
field, and a new term can become ready with its record.

- Taxonomy fields: one visible box, **Find or add a tag** (named after the
  namespace), replaces the Add and Create panels. Typing lists matches under it
  (a combobox and listbox, keyboard and screen reader operable): the term named
  exactly by the text apart from case and spacing first, then names starting
  with it, then words starting with it, then the rest, labels and aliases in
  every language. Each match says how many records use it; attached terms are
  marked, not offered twice. Choosing one attaches its chip at once, kept like
  any other value. Without scripts, Search lists the same ranked matches with
  native Add buttons. Removing a chip still detaches the term from that record
  only.
- No accidental twins: Create is offered only when no existing term has the same
  label in any language apart from case and spacing, or the same public page;
  that term leads the matches instead, and creating a look-alike adds the
  existing term and says so. Nothing existing is merged or changed. New term
  labels are stored without spaces at either end and with single spaces. In a
  one-language website Create makes the term from the typed text in one step;
  with several languages the form asks for the label in each.
- Ready together: a taxonomy namespace may set `"workflow": "with_referrer"`
  (profile schemas v1, v2 and v3; default `"separate"`, today's behaviour). Mark
  as ready and Mark changes as ready on a record then also mark as ready the new
  terms of that namespace it refers to (drafts never marked as ready before,
  with valid labels), in the same transaction, by the same person under the same
  permission, each audited. Published-only exact previews and releases take
  them with the record, not before. Archived terms and terms that were ready
  before keep the record waiting. A ready term with unpublished changes, such
  as a pending rename, never blocks a record: releases use its ready version
  until the change is marked as ready on the term's own page.
- A term's own page says under its label how many records use it and that a new
  label changes it on all of them, and, when the profile says where terms'
  pages are, what the label does to the page in each public language as it is
  typed: it stays, moves (saying whether the old address leads to the new
  one), stays for other terms with the same address, or joins another term's
  page.
- Profile API: `Content\TaxonomyTermAddresses`, an optional interface of a
  profile's site builder (`taxonomyTermPath()` and `taxonomyTermRedirects()`),
  registered in `engine-release-policy.json`; `RecordTypeDefinition::$workflow`.
  Reference Studio implements the addresses for disciplines and sectors.
  Profiles using `workflow` require engine 0.19.0. A change to `workflow` alone
  is content neutral on upgrade.
- Read-only JSON for signed-in editors: `GET /records/<namespace>?_matches=1&q=`
  and `GET /records/<namespace>/<id>?_rename_note=1&label__<language>=`. No
  migration or export format change.

## 0.18.1

- A new record no longer reloads after its first automatic keep. The page becomes
  the record's own in place: its address, heading, title and save time name
  the record, and the state, Mark as ready, Change status, Duplicate and the
  record's library upload appear, with the latest revision and edit sequence.
  On a host that serves requests concurrently (PHP-FPM), words typed while the
  reload was drawn were kept by the leaving page after the record's page had
  been drawn, so the next keep was refused with "This record changed while you
  were editing" although only that editor, in that tab, had written. Changes by
  another tab or person are still refused exactly as before.
- The live preview stays open across a new record's first keep, and when the
  record's page is opened again in the same tab.
- Keep responses also carry the record's `label` and its `savedText`. No
  migration, format or profile change.

## 0.18.0

Editors describe an image where it is used, at any time, and a decorative
video asks for no description.

- Describe in place: in a record's image fields, a video's poster and a Vimeo
  video's still, the line that says an image still needs a description is the
  control that opens the image's description card in its row, on saved and new
  records, after an upload or on any later visit. The card keeps itself like
  the record, with no Save button; activating the line again or Escape closes
  it, and the line updates at once (it offers to close the card once the image
  is described). Images just uploaded, including a video's first frame, open
  their cards by themselves. Without scripts the line links to the image's
  page. The cards that appeared only after an upload, under the field, are
  gone: one mechanism describes every row. Images beyond a field's maximum are
  described from the Media library. A full field no longer keeps its upload
  panel after an upload. The website icon's row no longer asks for a
  description, which publishing never required.
- Media pages opened from a record (a row's details link or its description
  line) lead back to it at the top, "← Back to “Title”", in place of the
  trail, also after saving and on a conflict. The way back is accepted only for
  the page of a record of this CMS (`?from=/records/{type}/{id}`), and rebuilt
  from it.
- Decorative video fields: the optional `video_reference.settings.decorative`
  (boolean, default `false`) says a field's video and poster are decoration over
  the record's own described image. Uploads and choices into it ask for no
  description, Publish does not require one for its files, the Media library
  does not count an image only decorative fields use, and publication accepts
  `alt=""` for those files. The rule is per use: the same image in another field
  still needs its description, and its own text is never changed.
- Profile API: `FieldDefinition::decorative()` and
  `FieldDefinition::describesMedia()` (false for a decorative video field and
  the website icon), `FrozenSnapshot::$decorativeMedia` (files held by
  decorative fields of the rendered records) and
  `VideoReference::decorativeMedia()`. Profiles using `decorative` require
  engine 0.18.0.
- Schemas: profile v1, v2 and v3 `videoSettings` accept `decorative`. No
  migration.
- Interface messages: `media.back` and `media.descriptions.close` are new;
  `media.descriptions.keep_record` is removed.

## 0.17.0

A site with about 6,000 images can now be previewed, published and upgraded,
not only exported, restored and imported.

- The website preview and its publication admit up to 2,200 selected records,
  7,000 media records, 28,000 derivatives, 6 MiB of selected text and a 16 MiB
  frozen snapshot (previously 2,000, 5,000, 20,000, 4 MiB and 4 MiB). Selected
  relationships stay at 32,000.
- Preview builds prepare in bounded, resumable steps: the worker verifies
  private images and draws sharing images for at most 60 seconds per claim and
  hands the job back without spending an attempt; a build that cannot succeed
  still ends as needing attention. Prepared images are kept in private storage
  between builds, and previews link them instead of copying them.
- Publication copies 64 files per batch, reads the approved preview's inventory
  once per invocation, and hashes the public files once for completion and its
  receipt; authenticating a receipt always hashes the current target. A release
  may hold 40,000 files and 8 GiB; the former 200 MiB ceiling on files other
  than video is removed.
- Upgrade backups record an inventory of private media (path, size, SHA-256)
  and copy only files that are not written once; previews and cached video
  frames are left out, so a site with about 6,000 images (9 GB) backs up in
  about 60 MB. Backups written by earlier engines still verify, qualify an apply
  and restore.
- Upgrade backup, and the in-place restores after a refused apply, in recovery
  and in rollback, run in bounded steps: repeat the same command while it exits
  2. `--maximum-seconds` and the request's `maximumSeconds` set each step
  (default 120); the HTTPS endpoint answers 202 and keeps its gate open until
  the operation completes. The upgrade client accepts responses up to 4 MiB.
- The upgrade database backup admits the export tier (2,000,000 rows, 3 GiB of
  encoded rows), captures in primary-key pages and restores in committed
  batches against the same fingerprint.
- Upgrade candidate checks and declared content mappings accept 10,000 records
  and 110,000 revisions (previously 500 and 5,000) and read each referenced
  record and media item once.
- Schemas: artifact v1 admits 40,000 files and public media entries (was 20,000
  and 10,000); feed snapshot v1 admits 10,000 images (was 5,000). The upgrade
  backup is format 2.

## 0.16.0

- The private chunked package (export v2) holds a site with about 6,000 images
  and room to grow: up to 10,000 records, 100,000 retained revisions, 100,000
  current relationships and 20,000 media records (was 2,000, 20,000, 32,000
  and 5,000), with four image widths for each media record, so 80,000
  derivatives and 100,032 private files in up to 64 GiB (was 20,000, 25,032
  and 8 GiB). Export, isolated restore and content import admit the same
  counts. The legacy v1 download and its reader keep their limits and meaning.
- Export, restore and import of such a library stay bounded and resumable at
  256 MiB and 120 seconds per invocation:
  - the export reader seeks each page from the previous key instead of
    scanning and sorting the whole collection for every page;
  - packaging and restore verify the whole library a second time in resumable
    steps, and the completing invocation checks that every file is still
    present at its size; a v2 dry run and a completed replay check presence
    and size, and every blob is verified before it is copied;
  - restore writes collections in multi-row statements and keeps recently read
    reference targets decoded during validation; an invocation that finishes
    preparing commits only with half its budget left, otherwise the next
    invocation commits from the start of its budget;
  - capture and a restore commit, each one transaction bounded by the package
    limits, run to completion within ten minutes of their own instead of
    rolling back at the invocation's deadline and failing again on retry;
  - content import reads originals' headers to plan, indexes relationships
    once, transfers up to 1,024 originals per invocation (64 by default from
    the CLI, still stopping at its time budget) and admits 32 MiB of current
    content while PHP has 16 MiB plus ten bytes per serialized byte available
    (about 20 MiB at 256 MiB).
  The measured budget, and how long the media worker takes to prepare an
  import's images, are in `docs/development/export-capacity.md`.
- The website preview keeps its measured bounds (2,000 selected records, 5,000
  media records, 20,000 derivatives, 32,000 selected relationships); they no
  longer follow the package limits.
- Settings measures retained history against 100,000 revisions.
- Formats: `schemas/portable-cms-export-v2.schema.json` admits up to 4,096
  record chunks (was 2,000); `formatVersion` stays 2. A package beyond the old
  counts is refused by an older engine, which fails closed. `ExportCapacity`
  gains `DERIVATIVES`, `FILES` and `FILE_BYTES`; the legacy file inventory is
  `EXPORT_MAX_FILES` and `EXPORT_MAX_FILE_BYTES`. `ExportGraph::validate()`
  takes the derivative bound. No migration.
- Interface messages: `export.capacity.scope` names the two derivative bounds
  (`legacy` and `chunked`) instead of one.

## 0.15.13

- A new record's image and video fields offer their uploads from the start, as
  a saved record's do: one-step upload, progress, the preparation line, limits
  refused before anything is sent, and a first-frame poster for a video. Opening
  a new record keeps nothing; the first upload keeps the record first, as
  automatic keeping would, and the files join the field on the record's own
  page. If the record cannot be kept, the field says nothing was uploaded.
  Without scripts, the native upload of a new record does the same
  (`/records/<type>/new/upload`), and Save follows as usual.
- In the Mediateca, a video chosen for the website itself (whose files stay
  images) brings the upload form back open with one line saying that a video
  belongs to its page, chosen under "Belongs to", or uploaded from that page's
  video field, naming the kinds of pages that have one. Nothing is received.
- Interface messages: added `client.upload.record_failed` and
  `media.upload.video_elsewhere`. No API, migration or format change.

## 0.15.12

- The record page's side rail stays in its column when a long label (such as
  the Catalan «Marcar com a «preparat per publicar»») does not fit: its buttons
  wrap instead of pushing the page into a sideways scroll.
- A value automatic keeping refuses no longer stops the rest of the editor.
  Choosing an image from the library and uploading still add to their fields,
  the rest of the record is kept and the refused value keeps its place and its
  error. On a new record, a choice made while its first edits are kept is now
  answered by the new record's page instead of doing nothing.
- Mark as ready, Change status, Duplicate and Preview the website wait while a
  field holds a refused value, and say so beside their button in the interface
  language, naming each field as a button that leads to it ("To continue, check
  Reference film."). Discard changes goes ahead, and a link leaves after the
  browser's own leave-page question. Without scripts, a refused status change
  names each field as a link to it in the editor.
- A Vimeo field names its still as its own part, Opening frame ("Fotograma
  inicial"), beside its address and title, chosen with Choose from library. An
  address without it is refused with "Choose this video's opening frame." The
  still stays part of the Vimeo value, so the contract is unchanged: a draft
  keeps everything else while the address waits for it. English, French and
  German now say opening frame, image d'ouverture and Startbild instead of
  poster image, apart from a record's own poster fields.
- A field error made of a field name and a sentence ends with one full stop.
- A page that asks for media preparation after an upload no longer stops while
  extra image widths wait. The answer counted queued jobs and widths still to
  queue in two reads; another worker queuing widths between them made both
  miss them and the page stopped asking, leaving them to the scheduled worker.
  One statement now counts both at one moment.
- Interface messages: added `client.keep.blocked`, `client.exact.blocked`,
  `vimeo.poster` and `vimeo.poster_required`; removed `vimeo.choose_poster`. No
  API, migration or format change.

## 0.15.11

- The exact website preview opened from the record editor shows the website
  alone: the bar above it ("The whole saved website, including drafts" and its
  reload link) is gone, and a note appears only when the record has no page of
  its own and the home page is shown instead. The waiting page no longer repeats
  that sentence.

## 0.15.10

- PHP under LiteSpeed (the `litespeed` SAPI) finishes the response and keeps
  working with `litespeed_finish_request()`, as PHP-FPM does with
  `fastcgi_finish_request()`. On such a host uploads are prepared after the
  response instead of before answering, and exact previews, holding builds and
  publication batches start right after the request instead of waiting for Cron.
  One check (`PostResponse`) decides for the compatibility report, the media wake
  mode, every post-response wake and the web entry point; PHP-FPM behaves as
  before.
- The compatibility report names the mechanism as `scheduler.postResponse`:
  `fastcgi`, `litespeed` or `none`. `scheduler.postResponseFunction` is true for
  either function, and a report from an older engine that has only that field
  reads as `fastcgi`. A LiteSpeed host reports `scheduler.mediaWake`
  `after_response` and no longer warns `media_preparation_waits_for_cron`.

## 0.15.9

- An upgrade no longer refuses an installation where an archived entry was
  deleted while an older revision of another entry still points at it. The
  candidate check reads older revisions as restore does: only the current and
  ready versions must find the entries they point to, and an older revision
  keeps the identity it was saved with. Installations holding such history need
  no repair; upgrading to this engine accepts it unchanged.
- A refused apply says why. The private journal records `failure`: the step, a
  stable code, the exception class, where the runtime threw it and identifiers
  that locate the cause, such as the record, revision, version and field a
  candidate check refused or a database SQLSTATE. Content, database messages,
  paths and secrets stay out; a message is kept only when the engine wrote it in
  plain words. The same entry goes to the private error log as
  `upgrade_refused`. The upgrade command prints it with its error code, the
  upgrade endpoint answers it beside `error` and `reference`, and
  `conventional-upgrade-client.php` prints the step and code instead of only
  saying that the endpoint failed.
- A revision the candidate check refuses fails with `candidate_revision_invalid`
  instead of the general `upgrade_preparation_failed`.

## 0.15.8

- Media that nothing uses can be deleted from its page or by selection in the
  library, after one confirmation. Used media lists its pages and Website
  settings as links instead. Copies inside published releases stay, so rollback
  still works.
- The records list's row menu archives, brings back to draft and, for archived
  entries, deletes. Deleting removes the entry's own unused files; files used
  elsewhere stay, images owned by the website and videos by the record that
  uses them. Pages pointing to the entry are named with links. The open menu
  sits below its row, and filter tabs keep whole labels on one line.
- Changing a record's status is one choice and one button, without a
  confirmation tick.
- Restore accepts older revisions that name files or records deleted since.
- Catalan administration: the media library is "Mediateca", buttons and actions
  use the infinitive, "web" replaces "lloc web", a video's still is "Fotograma
  inicial" and the focal point "Punt focal". Spanish follows for Mediateca,
  Fotograma inicial, Punto focal and "Listo para publicar". The accepted video
  upload message uses a plural in every language.
- On hosts that prepare media after the response, one web budget prepares at a
  time. It holds a private lock under the media root, so a page's wake that
  arrives between two of its jobs starts nothing and answers what remains.
  An upload's own wake still starts at once, and Cron never waits for the lock.

## 0.15.7

- Every reference to an administration file carries one `?v=` version:
  stylesheets, scripts, module imports inside the served modules and the live
  preview bridge. The version digests the engine version and the administration
  files, so it changes by itself with every release and never shows the engine
  version; a front server that caches static files for a long time no longer
  mixes one release's modules with another's. The bundle writes `public/assets/`
  with versioned imports and records the version in the private
  `admin-assets.json`. The hand-kept cache numbers are gone.
- After an upload, the record page keeps asking for media preparation until no
  work remains, not only until its own files are ready, so an image's widths no
  longer wait for the next Cron pass and the overview's queued line clears within
  seconds. `POST /api/jobs/wake` answers how many jobs it prepared and how many
  remain. On hosts that prepare after the response, a wake that finds a job being
  prepared leaves the work to that worker.
- Catalan administration: "la web" is feminine, "idioma" replaces "llengua", the
  ready action reads «Marca-ho com a «preparat per publicar»» and the ready state
  "Preparat per publicar", the editor is addressed as tu throughout and several
  literal translations are smoothed. Spanish administration: tú throughout,
  "Vistas previas" in the navigation and a few literal translations fixed.

## 0.15.6

- The live preview shows the website as it is being built: every draft is drawn,
  not only published content, so a page that lists drafts no longer comes out
  empty. A draft that cannot be drawn yet (required fields still empty, or
  content that needs attention) no longer blocks another record's preview: it is
  left out of that render and named after the status, each name leading to its
  record. The edited record still names its own empty required fields.
- Uploaded images and videos are ready within seconds on hosts that cannot
  finish a response and keep working (no `fastcgi_finish_request()`), instead
  of waiting for the next Cron pass. After each upload, and while a field shows
  files being prepared, the record page asks with `POST /api/jobs/wake`, and the
  server prepares at most four jobs before answering, only while PHP's
  `memory_limit` and `max_execution_time` leave room for a whole job (it asks
  for the time with `set_time_limit()` where allowed). Native uploads without
  scripts and `POST /jobs/wake` prepare before their page the same way.
- On hosts that do finish the response first, a wake now prepares up to ten
  jobs instead of one, so an image's extra widths and every file of a batch,
  such as a video's first-frame poster, no longer wait for Cron. Library,
  website and native field uploads wake work too.
- `cron_only` still means that web requests never prepare media. A host whose
  limits allow neither way is treated the same, and the compatibility report
  says which applies in `scheduler.mediaWake`, with the warning
  `media_preparation_waits_for_cron`.
- "Ready in a moment" is said only where a request prepares the file; a file
  that no request has prepared two minutes after its upload says when the
  scheduled worker will. Exact previews on hosts without post-response work say
  that they wait for the scheduled worker.
- The local sandbox prepares uploads like such a host, and
  `MEDIA_WORKER_INTERVAL` and `MEDIA_WAKE` reproduce a host's Cron or
  `cron_only`.

## 0.15.5

- Video fields work like image fields: Upload video beside Choose from library,
  then Upload poster image while the poster is missing. With scripts each upload
  is one button that opens the file chooser and uploads at once; a library video
  fills the field in one activation. Without scripts the upload form opens in
  place.
- An uploaded video and its poster now join the field, with progress, a
  preparing state that says when they will be ready, and rows that update by
  themselves.
- When the field has no poster, the browser makes one from the chosen video's
  first frame and uploads it with the video; the editor can replace it.
- A video that is too long, too wide or too high is refused before uploading,
  and one with sound right after, in plain words with the limit, the measure and
  what to do.
- Administration pages allow `media-src blob:` so the browser can read a chosen
  video before uploading it.
- The description cards under an image field no longer repeat the image's
  picture and name shown in its row; they follow the rows' order, keep a small
  gap between them, and screen readers still hear each name.

## 0.15.4

- Image descriptions written after an upload keep themselves like the rest of
  the record page, with the same "Saving" and "Saved at" status and quiet retry,
  and no Save button. A refused description shows its reason in its card in the
  field error style. Without scripts the native form and its Save button remain.
- An image that still needs a description says so once, in its field row,
  instead of also in its card below, and the row updates as soon as the
  description is kept, without a reload. While the image is being prepared the
  line is a quiet hint; it becomes the warning when the image is ready.
- Caption and credit open from a compact dashed "+ Caption and credit", like the
  image field's own Upload image and Choose from library, on the record page and
  on the media pages alike.

## 0.15.3

- Image fields: Upload images opens the file chooser and uploads what is chosen at
  once, beside Choose from library; without scripts it opens the upload form in
  place. Choosing an image from the library puts it in the field in one click or
  key press and closes the chooser.
- Uploads in an image field show each file's progress, say when an image being
  prepared will be ready, from the worker's heartbeat, update by themselves when
  it is, and say what to do when an upload or its preparation fails. Automatic
  keeping no longer reports an image in preparation as a failed save. The worker
  heartbeat records `intervalSeconds`, the time since its previous pass, and a
  read-only `GET /media/status?ids=` serves editors the states.
- Record slugs stay valid, unique web addresses. A collection's or taxonomy's
  slug is cleaned up as editors type, follows the title while a record is new or
  a draft, and is edited inside the address prefix it makes. Save, automatic
  keeping, the live preview and Mark as ready refuse a slug that is not lowercase
  letters, digits and single hyphens, proposing the address it would make, or one
  another record of the same type uses in that language, naming that record.
- Records of collections and taxonomies can be duplicated from their page and
  from a row menu in their list: a new draft with every value, the title marked
  as a copy in each language and a free slug (-2, -3, ...) in each language. It
  opens at once, is audited as `record_duplicated` and works without scripts.
- When the live preview cannot draw the page because required fields are empty,
  it names each by its label in the interface language, with the languages a
  translated field still misses, as a button that leads to the field; the field
  carries the required star in the danger colour until it is filled.
- The sidebar is easier to scan: small, slightly spaced uppercase section
  headings, more space between sections, no line under the logo, and the
  agency's heading read only by screen readers. The rich text toolbar's undo and
  redo are drawn as line icons.
- Automatic keeping errors use the field error style, and retyping a refused
  value keeps the refusal visible instead of showing Saving.
- A website build's asset version now comes from its frozen content instead of
  the snapshot's id, so two builds of equal content, such as before and after a
  backup is restored, are byte for byte the same again.

## 0.15.2

- The Website design page no longer scrolls sideways on narrow or zoomed
  screens: in a fieldset whose legend carries a help control, the first field
  was left beside the full-width legend and pushed past the right edge. Every
  element after such a legend now starts below it.
- The complete qualification is green again. Four browser and integration
  checks still described pages from before the administration redesign: the
  Wording page's former revision line, the language marker's former code, the
  publication mode as a single control, and the media page's former owner
  label. They now check the same behaviour on the current pages.

## 0.15.1

- Returning visitors get a release's new stylesheets and scripts even where the
  host caches static files for a long time regardless of the release's rules:
  every reference a website build makes to its own stable-named files (pages'
  href, src, poster and srcset, stylesheet url() and @import, relative module
  imports) carries `?v=` with one version per build, from the frozen snapshot,
  the profile package and the compiler. Media keep their content-named
  addresses; pages, robots.txt, sitemap.xml and llms.txt keep theirs.

## 0.15.0

- Every website release publishes `llms.txt`, a plain-text summary for AI
  assistants: the website name, an optional introduction per language written
  in Website settings, and each public page as a link with its own title and
  description, the sitemap's pages in the sitemap's order. Website settings
  get a "For AI assistants" section to turn it off or write the introductions.
- Website settings save while a language is off or in preparation. The form
  sent only the editing languages and the settings require all of them, so
  every save failed with a generic error.
- API and formats: `RouteDiscovery::listed()` returns the routes the sitemap lists.
  Website settings, their export embedding and the frozen snapshot's
  `websiteIdentity` accept an optional `llmsTxt` object; documents without it
  keep their meaning, llms.txt on without introductions.

## 0.14.7

- A website whose pages embed Vimeo's player can be published. Its build freezes
  the player's frame permission in the artifact and in its Apache rules, but the
  release check and the public `.htaccess` regenerated the rules without it, so
  every release of such a site was refused with `artifact_inventory_mismatch`.
  They now regenerate the rules with the permission the build froze.

## 0.14.6

- A review link left open in a background tab past its two-hour lease no longer
  locks its visitor out: failed requests on a viewer's file address do not
  count toward the throttle any more, and a viewer whose address is gone
  loads itself again for a fresh one. The throttle's own answer now says
  there were too many attempts instead of calling the link unavailable.
- In a review link the Vimeo player keeps playing in a hidden tab, as on the
  published site, and it leaves with its poster when the site swaps its page
  in place, as a profile's own navigation may, instead of staying over the
  next page.

## 0.14.5

- In an exact or shared preview, the Vimeo player keeps playing while the page
  scrolls or resizes: the page reports where its poster goes and the player
  follows, clipped to the viewer. A hidden viewer pauses it and a returning one
  resumes it. When the viewer leaves or the page moves on, the Play button
  comes back in place of the link to Vimeo, which now appears only when the
  provider does not answer.

## 0.14.4

- A shared preview, from a fixed link or a newest link, fills the window with
  nothing above it. The bar that named the site and the sharer and listed the
  preview's languages is gone; the browser tab keeps the private preview
  title and visitors change language through the site's own links.

## 0.14.3

- Record references are ordered rows, one record per row with the picture its
  type shares, its name and the remove and order controls, like image fields;
  taxonomy terms stay chips.
- On the Previews page, Open, Share and Delete sit on one line at the same
  size, Share folded reads as the small button it is, and on a phone a
  preview's words take their own height instead of a fixed one, with the
  actions under them. The links under the list sit at its right.
- The folded Search and sharing section no longer says "Nothing added yet"
  while its values are automatic.

## 0.14.2

- Explanations behind an "i" open over the page instead of in it. In browsers
  with popovers the text appears just under its control, within the page's
  side gutters, and nothing in the form moves; a click toggles it, a pointer
  resting on the control shows it until it leaves, and Escape, a click
  elsewhere or another control folds it. Other browsers keep the inline text,
  and without scripts the text still shows in the page.
- The record form's `* required fields` line is a footnote under the form,
  outside the white body, rather than its first line.

## 0.14.1

- The record page follows the agreed design more closely. Image fields show
  each image as one row, thumbnail, name, "Image details" and a quiet remove
  control, instead of a numbered card; a field that holds one image says
  "Choose image" and offers nothing more once it is full, except right after
  an upload it received. Video fields draw the same rows for the video and its
  poster image, with the rule folded into "Choose video", the two choices side
  by side, the poster choice appearing once there is a video, empty rows
  waiting hidden and no inline player. A Vimeo field with a profile hint carries
  one help control, folds its search inside "Choose poster image" per
  language, and links "Open on Vimeo" quietly. The language tag reads as part
  of the label ("Title · Català") instead of a badge. The rail is two cards:
  the saved time, the state with one sentence on what it means and Mark as
  ready as the primary action with Change status folded quietly, then "Preview
  while editing" and "Preview the website". Revision numbers, the facts list
  and the ready-revision notices are gone, the header says the state and the
  saved time, and the rail's saved time keeps the 24-hour clock. The library
  upload panel at the foot of Media appears only when no field carries its own
  upload, and the Description disclosure after the form is gone. Every changed
  string is in each administration language. Field values, actions, limits and
  upload rules are unchanged.

## 0.14.0

- The Wording page is folded by where each text appears. A search box at the
  top narrows the page without script. Entries sit in groups the profile's
  administration labels name through a new optional `group` per wording label,
  each group with a count, the first open and the rest opening on demand;
  texts without a group share "Other texts" and page address segments always
  form "Page addresses", with the warning about moving pages stated once.
  Each entry is one row: name, explanation behind the help control, a field per
  language by language name, and a quiet way back to the profile text. The save
  bar says that changes reach the website with the next release instead of a
  revision number. The administration labels schema gains the optional `group`,
  hence the minor version. The reference profile labels its texts into three groups in
  every administration language. Wording entries, their validation and how the
  compiler reads them are unchanged.

## 0.13.3

- The Media page and the media item page are quietened. Upload is the primary
  action, a disclosure that opens the native form in place with the size rule
  in one line. Filters All, Images, Videos and "Need a description" with its
  count sit beside the search; the videos filter appears only where the
  profile accepts video and the count only while it is above zero. Cards show
  thumbnail and name; a line appears only where there is something to do or to
  wait for: a file being prepared says when it will be ready, a failed file
  says to upload it again, and an image without a description names the
  languages it needs. "Describe selected" at the foot opens the batch page. The
  item page is one form: the image with its important point and a square crop
  beside it, or the video player, the size facts once, Name, a Description per
  language by language name with caption and credit folded, the decorative
  choice, Save and "Used in". Every explanation sits behind the help control
  and a ready file carries no state word anywhere.
- The Overview opens on two facts, when the content last changed and what the
  website shows now with a link to open it. The account line and the language
  count are gone. Editors no longer see a System card; owners see a "For the
  agency" card only while an upload is queued, retrying or stuck, or previews
  are not available, and Export is reached from the navigation alone.
- The library repository filters by kind and lists image descriptions so the
  "Need a description" count comes from stored text, not from a page. Every
  changed string is in each administration language. Upload rules, image
  processing and the batch description flow are unchanged.

## 0.13.2

- Video fields are tidied. The eligibility rule is one sentence stated once.
  The chosen video and poster image are two plainly named rows with a link to
  each media page and a quiet remove control; no numbered badges are drawn over
  their names any more. Each choice has one disclosure, "Choose video" or
  "Choose poster image" ("Change" once chosen), that holds the library search
  and paging, and the upload sits under the video one as in image fields. The
  poster appears once, on the player. Every changed string is in each
  administration language. Video limits, upload rules, the player, image fields
  and Vimeo fields are unchanged.

## 0.13.1

- Website settings is redesigned in the order of an editor's tasks. One line
  under the heading says what the public website shows now. "Website" holds
  the name, with where it appears, and the icon: the rule first, the chosen
  image previewed at the 32, 180 and 512 pixel sizes it becomes, and a chooser
  that lists only images that qualify. "Before launch" asks what the next
  release publishes as two explained choices, shows the message and contact
  per language by language name for the public languages only, and asks for a
  confirmation only when going back from the website to the coming soon page.
  "Administration appearance" comes last with the logo and its dark mode
  variant, each shown on its backing, and choosers that list only images that
  fit. Saving says it saved and names the next step on Releases. Every failure
  is a sentence; operator notes, locale codes and the atomic delivery sentence
  leave the page. Editors read the page; owners and administrators change it.
  The settings and their meaning are unchanged.

## 0.13.0

- Previews reads as seeing the website as it would be published: one form
  offers "Content marked ready" or "Everything, drafts included" with their
  consequence and one button, "Preview the website"; previews are named by
  their time in the site's zone, say who made them, tag drafts and languages in
  preparation, and offer Open, Share and a quiet Delete; the pending notice
  shows only when something is pending; bulk selection appears on request or
  beyond one page; a preview's page is titled by its time. Identities and
  hashes leave the page.
- Sharing is one Share panel on every ready preview, for every account: what
  the link shows (this preview, or always the newest preview), for how long
  (1, 7 or 30 days, 7 by default) and who it is for (a note). The result is
  the complete link with Copy and a sentence saying what it shows and until
  when. "Shared links" lists each link by its note, what it shows, until when
  in the site's time zone and by whom, with Copy, Extend and Stop; an expired
  link keeps Extend and Remove. The viewer shows a thin bar, "Preview of
  <site>, not public, shared by <name>", with the preview's languages. The one
  hour option, link identities, UTC times, the separate newest links section
  and the manifest address leave the administration; the bearer manifest route
  is unchanged and documented.
- Migration 0033 adds a note and a sealed copy of the secret to share and
  newest links, so a link can be copied again; authorization still uses only
  the hash. Links can be extended from today. Previews carry their creator.
  Share secrets are sealed with AES-256-GCM under a key derived from the
  installation's throttle secret.

## 0.12.13

- Releases is redesigned around one publish form and plain language: an "On
  the website now" card with the time, the person and a link to the website;
  a "Ready to publish" form that lists candidates by what they are and when
  they were built, folds older coming soon builds, asks Now or a date, takes
  one confirmation and one Publish button, and offers the coming soon build
  as a secondary action; "Scheduled" with Move and Cancel; and "Earlier
  releases" with dated rows, a readable status, Restore and a quiet Remove.
  No identities, hashes or worker words remain; failures are a sentence with
  the code folded for the agency. Releases now carry their creation and
  update times. The publication model and scheduling rules are unchanged.
- On Installation, the release identity keeps its cell to itself again; its
  folded explanation is a second definition of the same term, so operator
  tooling that reads the cell finds the identity alone.

## 0.12.12

- Explanations fold behind a small "i" control beside the label, legend or
  heading they belong to: profile field hints, group purposes on Wording, the
  design groups, the media detail and the other pages that printed help under
  a control. The text stays in the page for assistive technology and shows
  inline without scripts. Required fields carry a star after the label with
  one "* required fields" line per record form, and the words Required and
  optional leave the labels. Stylesheet and shell scripts are versioned.

## 0.12.11

- A record's rail no longer says Publish. The action reads Mark as ready, a
  ready record offers Back to draft as a confirmed native action, and the
  states read Draft, Ready and Ready, with changes in every administration
  language; Publish is the word of Releases and of the Previews' explanation
  of what a release publishes. The stored states, the status route and the
  publication model are unchanged.

## 0.12.10

- The administration sidebar groups destinations by the editor's work: Content
  (every record type, then Media), Publish (Previews and Releases whenever the
  installation serves them, whatever the profile's navigation declares) and
  Website (Settings, Languages and Wording for everyone, plus Content names,
  Design and Accounts for owners and administrators). Installation, Revision
  history and Export sit in a "For the agency" foot that editors do not see,
  and the footer no longer repeats Releases. No profile API, migration or
  export format changes.

## 0.12.9

- Reserve the first scheduled worker slot for exact previews and holding builds,
  sharing the remaining job and time budget with media. Empty lanes lend their
  slots to the other lane. Heartbeats include explicit per-lane processing and
  queued counts. No profile API, migration or export format changes.

## 0.12.8

- Upgrade and migration HTTPS clients send `Content-Type: application/json`
  with their empty POST bodies so shared-host front servers do not reject them
  before PHP runs. No profile API, migration or export format changes.

## 0.12.7

- The CMS document root's `.htaccess` keeps the host's own lines, such as the
  PHP handler block a shared host's panel writes to select a version, above a
  marker line; the engine's rules follow the marker and only they are rewritten
  when a backup installs the stable front controller. A file from before the
  marker is adopted once. Dry runs report the file's state and the handler it
  names. No profile API, migration or export format changes.

## 0.12.6

- Include Apache licence, copyright, third-party inventory and retained upstream
  notices in installed runtime bundles. No profile API, migration or export
  format changes.

## 0.12.5

- Automatic record keeping retains the last valid integer and decimal values
  when an edit is rejected. Valid sibling edits still save, and optional numbers
  can still be cleared deliberately. No profile API, migration or format changes.

## 0.12.4

- Exact and shared preview shells host Vimeo players outside their opaque pages.
  A validated Play request keeps the poster until readiness, preserves autoplay
  and do-not-track, and sends only the CMS origin as referrer. Scrolling, resizing,
  navigation and failures restore the poster/link. Page isolation, popup limits
  and ordinary public/direct-artifact playback are preserved.

## 0.12.3

- Vimeo posters remain visible until the player acknowledges readiness. Failed or
  unresponsive players restore the Vimeo link after at most five seconds, including
  the live workspace and opaque preview sandboxes. Playback still starts only on Play.
  Shared viewers open validated Vimeo fallback links through their shell while
  preserving the sandbox's denial of arbitrary popups.

## 0.12.2

- Opening a pending exact preview wakes one preview job after the response on
  qualified FastCGI hosts, matching ordinary preview creation. Reusing a ready
  preview wakes no work. Waiting pages distinguish queued and building states
  and explain scheduled-worker waits on cron-only installations in all five
  administration languages. Public artifacts and portable formats are unchanged.

## 0.12.1
- The administration shell primes scripted record controls before first paint,
  avoiding a flash of native Save and Preview changes buttons. Native controls
  return if enhancement fails; scripts-disabled forms keep their save-first help.
  Text entered before handoff is kept, and language-button names stay stable.
  Profile, database and portable formats are unchanged.

## 0.12.0

- The record save bar separates Live preview from Open exact preview. Exact
  previews wait for automatic keeping, include drafts, reuse an unchanged kept
  site and otherwise show bounded build progress with ordinary diagnostics.
  Native forms save nothing and explain saving first.
- Signed-in newest addresses retain the record's page (or its home fallback) on
  reload while immutable files stay pinned. Migration 0032 adds bounded, hash-only
  file leases tied to live editorial sessions; no guest share link is created.
  Public artifacts and normalized export/restore formats are unchanged.

## 0.11.0

- Record edits are kept automatically with scripts: after a short pause, on blur,
  and when hiding or leaving the page. The save bar reports progress, saved time,
  failures and Retry; native Save remains available without scripts.
- Automatic saves share one editing revision per page and person until ten
  minutes of inactivity, an intervening save, publication or an exact preview.
  Every commit advances the site sequence for optimistic concurrency. Published
  and previewed revisions remain unchanged. Migration 0031 adds private editing
  metadata; exports retain the authored revisions without transferring sessions.
- Invalid fields retain their previous stored value while valid fields are kept;
  all local input stays visible. Serialized retries survive connectivity and
  sign-in failures without retyping, and stale tabs open the native conflict view.
  Previews and publication wait for pending edits. New records become drafts on
  the first kept change. Interface text is available in all five languages.

## 0.10.0
- Keep 50 historical revisions per record by default, with administrator settings
  from 10 to 500. Current and published revisions are additional protected heads.
  Saves prune bounded batches atomically; confirmed reductions support resumable
  cleanup, removal audits and a measured export-capacity warning.
- Migration 0030 adds installation-local history settings and cleanup progress.
  It does not delete history. Frozen previews/releases retain exact content;
  normalized export/restore formats are unchanged and retain revision gaps.

## 0.9.0

- Fixed and newest shared review pages run the website's scripts with the published-site policy
  inside an opaque-origin sandbox. The private notice stays in the outer viewer;
  forms, popups, storage and administration access remain blocked.
- Migration 0029 adds hashed, share-bound file capabilities with a renewable
  two-hour lifetime, immediate parent revocation and deletion checks, and bounded
  inventory. Newest browser leases remain on their resolved build through renewal;
  bearer downloads are unchanged. Installed behavior changes; profile APIs and portable formats are unchanged.

## 0.8.0

- Publication administrators can create revocable newest-preview links for up to
  30 days. Browser viewers follow the newest ready website preview on reload;
  bearer-authenticated manifest redirects pin complete tool downloads to one
  verified build. Fixed preview shares retain their existing behavior.
- Migration 0028 adds hash-only newest-preview capabilities, per-preview audited
  resolutions and an index for newest ready website builds. Revocation and expiry
  close pinned addresses too; normalized content/export formats are unchanged.

## 0.7.0

- Records retain a published revision independently of current edits. Saving a
  published record leaves the next release unchanged; Publish changes validates
  and selects the saved version. Confirmed Discard changes appends a clean
  revision containing the published content, retaining history.
- Published-only exact previews and releases use the published revision and its
  relationships. Draft-inclusive and live previews use current revisions.
  Editors see pending changes, the published revision, and the latest edit time;
  record lists filter pending changes and previews count them in five languages.
- Migration 0027 pins existing Published records and retains relationship
  projections for both heads. Draft and archived records have no published head.
  Normalized export v1/v2 gain optional `publishedRevisionId`; legacy exports
  retain their original meaning. Restore, database reports and upgrade checks
  preserve and account for the published version. Profile field APIs are unchanged.

## 0.6.0

- Profile API: `vimeo_video` fields store a normalized external reference, an
  owned poster and an authored title, with optional localization. Native controls
  accept Vimeo addresses without fetching metadata or embedding a player.
- `VimeoPlayer::render()` renders a local poster and accessible Play button,
  retaining a Vimeo link without scripts. Only Play loads the DNT player.
  Public, live, exact and shared previews conditionally permit the Vimeo frame;
  shared previews grant only the checksum-pinned engine player script.
- Profile v1/v2/v3, snapshot v1 and export v1/v2 gain the additive value contract.
  Artifact v1 optionally records the single allowed frame origin. Profiles without
  a value retain their public bytes and policy. Database migrations: none.

## 0.5.1

- Video fields use visual video and poster pickers with native, muted players.
  Record editors load no video bytes until playback; media details load metadata.
- Ready library videos show duration and browser-captured frames. Small private
  frame hints regenerate after restore and never become authored poster images.
- Profile API, export contracts and database migrations: unchanged.

## 0.5.0

- Profile API: fields accept an optional plain-text `hint` of up to 160
  characters. Administration labels may translate hints by field path. Profile
  v1/v2/v3 and administration-labels v1 schemas gain these additive properties;
  hint-only upgrades preserve authored content without a mapping.
- Image fields offer library selection and a collapsed native uploader through
  one Add images control. Upload guidance is compact and uses each video field's
  own limit. Record media-description guidance appears once.
- Single-language editing hides language tags. Details fields stay together in
  profile order, and the media library names both images and videos.
- Rich text settings accept `maximumBlocks: 1` for a compact single-line editor
  with the permitted marks. Save, preview, publication, restore and import enforce
  the same block bound; unconfigured rich text fields retain their behavior.
- Database migrations: none. Export, snapshot and installed bundle envelopes
  retain their existing contracts.

## 0.4.0

- Video fields optionally restrict duration, width, height and sound alongside file size.
  Editor choices, saves, publication and portable/frozen graphs share the limits.
- Frozen prepared media exposes verified duration and audio-track presence to renderers.
  Legacy prepared bytes are inspected on demand; no database migration is required.

## 0.3.1

- Sign-in keeps its single accessible heading visually hidden and reduces small
  print to the Portable CMS name and site version. Logo, icon and monogram
  branding retain their existing frames and fallbacks.
- Every signed-in role sees the engine and site versions at the end of the
  account disclosure. Anonymous sign-in, errors and logo delivery expose no
  engine version or source revision.
- Profile API: unchanged. Database migrations: none. Profile manifests, exports
  and installed package formats retain their existing contracts.

## 0.3.0

- The native editor composes typed blocks with translated collapsible cards,
  add/insert, move, duplicate and remove actions, grip dragging and live-preview
  field links. Actions preserve unsaved values, languages and revision conflicts;
  invalid fields open their cards, and unavailable video controls retain saved values.
- Profile API: `Blocks::items()` adds an optional trailing `partial` flag for
  transient editor envelopes below their item minimum. Its default remains
  strict; saved, frozen and exported content retains the existing requirements.
  The documented blocks module is now registered in the profile API release gate.
- Selected Website logos lead the administration and sign-in branding while
  fallback icons retain the visible Website name and secondary product details.
- Database migrations: none. Profile manifests, canonical block values, export
  formats and installed package formats retain their existing contracts.

## 0.2.0

Profile-facing additions and changes since 0.1.2:

- `FieldMarks::itemAttribute()` and `blockAttribute()` for live group and rich-text
  editing; reusable field groups in profile manifest v3; typed content blocks.
- Responsive raster widths and authored media descriptions/focal points in frozen
  media; Website-owned raster images use explicit null ownership without a record.
- Multi-face font families in design registries v2, including weight/style bounds.
- Opt-in static content feeds and their activation/retention contracts.
- Installation-owned site sequence and language-text deletion, scheduled frozen
  releases, Website administration logos, and broader native editorial controls.

Forward database migrations introduced since 0.1.2:

- `0021-site-sequence`: commit-ordered changes and release ordering.
- `0022-language-text-deletions`: bounded resumable deletion of off-language text.
- `0023-content-feed`: public activation history and retained feed work.
- `0024-content-import`: source checkpoints for import into an existing installation.
- `0025-release-schedules`: durable approval and revisioned scheduling.
- `0026-website-owned-images`: nullable image ownership and upload/import receipts.

Formats and operator behavior:

- Full-history normalized export v2 with bounded checksum-addressed JSONL chunks;
  private content-package v1 handover proof and resumable installed operators.
- Profile v3 field groups; design registries v2; feed v1 discovery, snapshot,
  page and activation documents; additive snapshot/export Website image ownership.
- Bundles record the engine version, source Git revision and whether the checkout
  was dirty, in both the checksum inventory manifest and private runtime marker.
  Upgrade dry runs report current and incoming build provenance. Legacy builds
  remain readable with explicitly unknown source revision/dirty state.
- Incompatible profiles fail before rendering or installation database work, with
  required and running versions in safe operator errors. The repository gate
  requires a minor bump for migrations, structural contracts and declared profile
  API changes, and a version increase for other runtime fixes.
- Engine-range-only profile updates with identical known record contracts need
  no content mapping, after both packages pass their respective engine checks.
- Reference Studio 1.1.1 corrects its engine minimum to 0.2.0 for the APIs it uses;
  content mappings, public routes and authored values retain their meaning.
