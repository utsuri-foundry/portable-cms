# Configure uploads and media workers

Operators configure private storage and a scheduled worker. Developers use the
upload protocol and persistence rules below. For descriptions, focal points and
video selection in the CMS, see [working with media](conventional-cms-media.md).

Configure cron even on a host that can start work after a web response: cron is
the recovery path when a request or process ends early. Qualify the actual web
and CLI PHP environments before enabling a capability.

## Protocol

Raster uploads accept JPEG, PNG and WebP with these limits:

| Input | Limit |
| --- | --- |
| Original file | 40 MiB |
| Decoded geometry | 25 million pixels; 20,000 pixels on either axis |
| Upload part | Exactly 5 MiB, except the final remainder |
| Unfinished session | Expires after 24 hours |

Record uploads name protocol version 1, the record and its current revision, a
bounded browser upload ID, filename, declared type and exact byte size. Website
uploads use the same service without a record/revision; since engine 0.20.0 the
Mediateca creates them through `POST /api/media-uploads`, whose body is the same
without `expectedRevision` (a body naming one is refused). A website video's
size is bounded by the qualified host ceiling and the greatest video field
allowance of the profile.

The authenticated JSON routes are:

```text
POST   /api/records/{type}/{record}/media-uploads
POST   /api/media-uploads
GET    /api/media-uploads/{session}
PUT    /api/media-uploads/{session}/parts/{number}
POST   /api/media-uploads/{session}/complete
DELETE /api/media-uploads/{session}
GET    /api/jobs/{job}
```

Every mutation requires the existing session-bound CSRF header and exact same-origin policy. Responses contain only stable errors, public upload progress, media metadata, and job metadata. Filesystem paths, database details, active client keys, part checksums, and provider configuration remain private.

The external native ES-module island stores only the client upload ID in `sessionStorage`. Re-selecting the same file asks the server for authoritative completed parts and transmits only missing parts. Multiple selected files are processed sequentially so browser and host memory remain bounded.

## Storage and persistence

Migration `0004-media-uploads.sql` adds generic media, upload-session, upload-part, and job tables. Media belongs to a stable generic record or, since migration `0026`, the website itself (raster images, and since `0034` prepared videos). An active client key makes creation idempotent per ownership scope, editor, and browser upload ID. Completion creates the media record, queues one `media_derivatives` job, closes the session, and appends one attributed audit event in a single transaction.

Parts and originals live below the configured private media root, which defaults beside the owner-only runtime configuration and outside the document root. Part writes use new temporary files, bounded streaming, SHA-256, exact byte counts, owner-only permissions, and atomic rename. Completion streams parts in order into a private temporary original, verifies total size and declared JPEG, PNG, or WebP signature, then atomically commits it. Invalid signatures are deleted and terminally rejected. Parts are removed only after durable database completion, allowing safe retry after an interrupted assembly or transaction.

The runtime refuses unsafe roots and insufficient disk headroom. Opaque IDs determine paths; filenames never do. No uploaded bytes are served from the public document root or interpreted by PHP.

## First derivative and durable execution

The image recipe checks header geometry before decoding. It processes the first
frame, auto-orients, converts to sRGB, strips metadata and produces quality-78
WebP without upscaling. The default width is 960 pixels; other widths are described
in [responsive images](conventional-cms-media.md#responsive-image-widths).

Each derivative records its processor/version, normalized recipe, byte count,
dimensions and checksum. The geometry limit applies before full decode, including
to rejected sources. Qualification must measure native ImageMagick memory as well
as PHP allocations.

The filesystem commits the verified derivative below the private media root before one MariaDB transaction marks the media ready, inserts immutable derivative metadata, completes the matching leased job, and appends an attributed audit event. A retry may reuse an existing file only when its size and checksum match exactly. Conflicting bytes at the same logical key fail terminally.

Job claiming uses an atomic ordered MariaDB update with a random 256-bit, 15-minute lease and increments the attempt before work begins. Only the current unexpired lease may complete or fail. Retryable infrastructure failures return to the queue with bounded backoff until the maximum attempt count; invalid or unsafe sources move both job and media to `needs_attention` with a stable code and no internal diagnostic in the browser.

Installations select either `post_response` or `cron_only` as their bounded media wake strategy; unknown values fail closed. The next section says which requests prepare media under each. The editor uploads every selected original sequentially and durably queues the complete batch before polling derivative jobs, so processing latency cannot prevent later originals from reaching durable storage on a cron-only installation. It reports ready, queued/retrying, or needs-attention state without reloading. `tools/conventional-media-worker.php` is the authoritative cron recovery path; it accepts bounded job/time budgets, records an owner-only heartbeat with job counts, elapsed milliseconds, PHP-allocator peak bytes, and Linux peak resident-process bytes, and requires only the private runtime configuration path. PHP and resident memory are deliberately separate because ImageMagick uses native allocations outside PHP's memory counter.

### Requests that wake work after the response

With `mediaWakeStrategy: post_response` on a PHP that can finish a response and
keep working, the web entry point sends and finishes the response before running
bounded work. One check in the engine (`PostResponse`) decides how, and the
compatibility report shows its answer as `scheduler.postResponse`:

| `scheduler.postResponse` | PHP | Finishes with |
| --- | --- | --- |
| `fastcgi` | PHP-FPM | `fastcgi_finish_request()` |
| `litespeed` | LiteSpeed (LSAPI, `litespeed` SAPI) | `litespeed_finish_request()` |
| `none` | CGI, the built-in server, or both functions disabled | nothing; see below |

Where both functions exist, `fastcgi_finish_request()` is used. Requests that run
work after the response:

- Media upload completion (`POST /api/media-uploads/<id>/complete`), native record
  uploads (`POST /records/<type>/<id>/upload`), `POST /jobs/wake`,
  `POST /api/jobs/wake`, and any other accepted request that queued media (a
  library or website upload, a native field upload) run the media budget below.
- Preview creation from the previews list or preview page (`POST /previews`,
  `202`), and a pending exact opening from the record editor
  (`POST /records/<type>/<id>/exact-preview`, `303` to a waiting address), run
  one leased preview job from the shared queue. A ready exact preview is reused
  without waking work. Rejected requests and waiting/status GETs wake nothing.
- `POST /releases` with `action=build_holding` wakes one preview job. Other
  accepted release actions retain their existing bounded publication wake.

The media budget after the response claims up to ten jobs, starting new ones for
twenty seconds. It continues past the first job because preparing an image makes
more: its extra [widths](conventional-cms-media.md#responsive-image-widths) are
queued when the next job is claimed, and a batch or a video's first-frame poster
queues several files. Earlier releases ran one job, so the widths, and the second
file of a batch, waited for the next Cron pass.

When that budget ends with work left, a batch of large images for example, the
record page asks for the rest: after an upload it sends `POST /api/jobs/wake`
every three seconds while the answer says media work remains, for at most two
minutes after the upload and until a request fails. The answer comes before the
work, so it counts what that work starts on. One web budget runs at a time: it
holds a non-blocking lock on the private `media-wake.lock` file under the media
root for as long as it runs. A page's wake that cannot take the lock, or that
finds a job being prepared by Cron, starts nothing and leaves the work to the
budget or Cron pass already running, so one page never runs several budgets at
once, not even in the moment between one job completing and the next being
claimed. An upload's own wake takes the lock when it is free and otherwise still
starts its budget, because its page waits for that job; claims stay atomic, so
two budgets never prepare one job twice. Cron never takes the lock: it remains
the recovery path, and a web request that holds the lock cannot keep it from
expired leases or queued work.

#### Finishing the response under LiteSpeed

`litespeed_finish_request()` does what `fastcgi_finish_request()` does: it ends
every PHP output buffer, sends the headers and the rest of the body, and closes
PHP's connection to the web server, so the browser has its whole answer while
the script continues. The engine therefore finishes the same way under both, with
no extra flushing or `Connection` header. The differences that matter:

- Output after finishing is discarded under LiteSpeed and never stops the script;
  under PHP-FPM it would. The entry point calls `ignore_user_abort(true)` after
  finishing under both.
- LiteSpeed kills a PHP process whose browser disconnects before the response is
  finished, and does not honour `ignore_user_abort()` for that. Work after the
  response starts only once it is finished. On a host where requests that prepare
  before answering are cut short, the `noabort` environment variable for the CMS
  address keeps them running (for example `SetEnv noabort 1` inside
  `<IfModule Litespeed>` in the host's lines of the CMS `.htaccess`).
- PHP's `max_execution_time` keeps counting after finishing under both, and the
  media budget accounts for it as above. In ProcessGroup mode LiteSpeed also ends
  a request that runs longer than `LSAPI_MAX_PROCESS_TIME` (3600 seconds by
  default), far beyond any web budget here.
- A process stopped anyway, by a limit or the host, leaves its job leased; the
  scheduled worker takes it over when the lease expires, as on any host.

### Requests that prepare media before answering

Some shared hosts cannot finish a response and keep working
(`scheduler.postResponse` is `none`): PHP runs as CGI or the host disables both
functions. Neither can the PHP built-in server of the local sandbox. With
`post_response` there, media is prepared inside a request, before it answers:

- After each upload completes, the record page asks with `POST /api/jobs/wake`
  (session cookie and `X-CSRF-Token`, editors only, `keepalive` so it survives the
  form round trip). The upload itself answers at once.
- While a field shows files being prepared, and after an upload until no media
  work remains, the page asks again: at once when the last request prepared
  something, otherwise before each three-second status check. It stops two
  minutes after the upload or when a request fails. An image's extra widths are
  queued after the image is ready, so the page keeps asking after its own files
  look ready.
- `POST /jobs/wake` from the overview, and native uploads without scripts
  (record, field, library and website uploads), prepare before their page.

Each such request claims at most four jobs (one image and its widths), starting new
ones for ten seconds. Before each job it checks PHP's limits: it needs 64 MiB of
`memory_limit` beyond what the request uses, and 60 seconds of
`max_execution_time` (ImageMagick's own 45-second limit plus storage). When less
time is left it asks for 60 seconds with `set_time_limit()`; when the host
disallows that, the job stays queued. A limit therefore never stops a job halfway
and leaves its lease to expire. The request ignores a closed connection, so a
browser that leaves does not interrupt a job (LiteSpeed needs `noabort` for that,
as described above). Concurrent requests claim different jobs through the atomic
lease. Anything left queued is prepared by the next request or by Cron.

`POST /api/jobs/wake` answers `{"accepted":true,"prepared":4,"remaining":12}`:
the jobs this request prepared, and the media jobs that remain. The remaining
count includes jobs a claim may take now, the image widths the next claim would
queue, and jobs another request or Cron is preparing. It leaves out jobs waiting
for a later retry. Hosts that only prepare on schedule answer `{"accepted":true}`,
and their pages do not ask.

The installation decides once per request which mode applies (`MediaWake`): after
the response, before answering, or scheduled. Before answering needs no
`max_execution_time` limit, a limit of at least 120 seconds or `set_time_limit()`,
and a `memory_limit` of at least 128 MiB or none. A host that offers neither mode
is scheduled. The [compatibility report](conventional-host-probe.md) shows the
mode as `scheduler.mediaWake` and warns `media_preparation_waits_for_cron` for
scheduled hosts.

Files being prepared say "Ready in a moment" after the response or while pages
ask, and the scheduled worker's estimate otherwise. A file that a request has not
prepared within two minutes of its upload falls back to that estimate, so a failed
request never keeps promising a moment. Without post-response work
(`scheduler.postResponse` is `none`), exact previews and publication still wait
for Cron.

### Scheduled only

With `cron_only`, web requests only queue work: no upload, wake or preview
request prepares anything, and pages do not ask. Choose it when the web PHP should
never decode images, for example when it lacks Imagick, its limits are smaller
than the CLI's or the host forbids long requests. Configure
`tools/conventional-media-worker.php` on the host scheduler for both ordinary
builds and recovery. The exact-preview tab distinguishes queued from building and,
when previews wait for Cron, explains that it waits for the scheduled worker. That
wait follows the host's cron interval. Its two-second Refresh header and manual
**Refresh status** link continue until ready or failed. Files being prepared say
when the next pass will come, from the worker's heartbeat.

## Cron recovery acceptance

The CLI worker must run through the host's actual cron PHP binary and account, not through an interactive shell with potentially different extensions or limits. A representative invocation is:

```text
/usr/bin/php /absolute/private/runtime/tools/conventional-media-worker.php --config=/absolute/private/cms.json --max-jobs=3 --max-seconds=50
```

1. During qualification, schedule one-minute runs using the host's real cron PHP
   binary and account. Enable no-overlap scheduling if available.
2. Confirm that an empty invocation updates private `worker-heartbeat.json`.
3. Set `mediaWakeStrategy` to `cron_only`, interrupt and resume an upload, and
   verify cron completes the durable job without a web wake.
4. Review counts, elapsed time, PHP peak and resident-process peak memory. Heartbeat
   v2 also records up to ten per-job measurements and retained memory growth.
5. Queue an exact preview or holding build while uploads keep media queued.
   Confirm that the next pass attempts a preview first, and inspect both lanes'
   processed and queued counts using the [per-pass budget](conventional-cms-media.md#scheduled-worker-budget).
6. Restore the selected operating strategy after testing.

Do not infer native-memory use from PHP's allocator counter. Test sustained work
and every enabled image width on the actual host.

Database leases remain authoritative even when the scheduler offers an exclusive option. The isolated MariaDB integration uses separate connections to prove that a second worker cannot steal a live lease or consume an attempt, then advances beyond expiry and proves that another worker can reclaim and complete it.
