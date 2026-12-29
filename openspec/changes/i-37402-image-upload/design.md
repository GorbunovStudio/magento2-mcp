# Design

## Context

The module already provides what the upload builds on:

- the write gate: a `WriteMode::WRITE` tool needs `magebit_mcp/general/allow_writes` and the token's `allow_writes`;
- the per-call permission checks in `ToolsCallHandler` and `AuthenticatedContextProvider`, which gives `execute()` the Admin user;
- the `mcp` frontend route and `Model/Url/PublicUrlBuilder`;
- the change flow (`i-37398-change-flow`): a module's preview saves a pending change that lives at most `ModuleConfig::MAX_CHANGE_LIFETIME_MINUTES` (60), and its handler applies it.

`Budsies_Mcp` first built this upload for product customization images (change `i-37402-magento-mcp-customizations` in the Magento repository). This change moves it here under a general tool name and with an `applied` folder, makes the size and dimension limits settings, bounds the memory of processing, compresses the stored images, and requires the `imagick` extension in `composer.json`. The Budsies option value image preview becomes the first consumer.

The first version stored JPEG at quality 90, where ImageMagick keeps full chroma resolution (4:4:4), and PNG with Imagick's defaults. On sample images from the Budsies media, that made 1,500 × 1,500 JPEG uploads 35–40 % larger than uploaded (309 KB became 426 KB; quality 82 with 4:2:0 gave 352 KB), and left 220–400 KB PNGs almost unchanged, where `pngquant` made them 3.5–4 times smaller. The compression below uses Imagick settings and the `pngquant` binary already in the Budsies image, with no new dependency.

## Goals / Non-Goals

**Goals:**

- Any module can take an image uploaded outside MCP into its own preview and apply, without its own endpoint or storage.
- The image bytes never pass through the model, and an upload changes nothing until a preview that uses it is applied.
- Additive: new files and `etc/` entries only, so upstream rebases stay simple.

**Non-Goals:**

- Image types other than JPEG and PNG output, and files that are not images.
- Deleting applied copies, even when a later change replaces them, and copies left by an apply that rolled back.
- A tool that lists or deletes uploads.

## Decisions

### Tool

`Tool/Media/ImageUploadLink` registers `media.image.upload_link` in `ToolRegistry`, with `Magebit_Mcp::tool_media_image_upload_link` in `etc/acl.xml` next to the change tools and a `media` domain label "Media".

- **Input.** `uploads`: 1 to 10 entries of `{format?}`, where `format` is `jpeg` or `png`.
- **Result.** Per upload: `upload_id`, `upload_url`, `expires_at` and `command`. The audit summary holds the count and the upload IDs, never a token.
- **Mode.** `WriteMode::WRITE`, because a link lets the client write a file into media. The write gate therefore refuses it on a server or connection without changes allowed.
- **Description.** Generic: what the link is for, that the `upload_id` goes to a module's preview tool, how to run the command with `FILE` set, and that the upload response gives the stored format and size or the refusal with the limit. It states no limit, since the limits are settings; the endpoint's refusal names the limit in force.
- **Permissions.** Only its own resource. It wraps no Magento Admin action, so it has no underlying resource, and it knows nothing of the module that will use the image. An upload is unusable until a module's preview takes it, and that preview and its apply check the module's own permissions.
- **Upload ID** is a random UUID from `Magento\Framework\DataObject\IdentityGeneratorInterface`.
- **Command.** The tool takes no file name. Each command reads the file path from a shell variable that the agent sets, so no client text is ever interpolated: `curl -sS --globoff -T "$FILE" -H 'Authorization: Bearer <token>' '<url>'`. The token is base64url and the URL is built by `PublicUrlBuilder`, so both are safe inside single quotes. `--globoff` stops curl from expanding brackets and braces in the path. The JSON response says whether the upload was accepted.

### Token

`Model/Upload/UploadToken`: base64url JSON `{upload ID, Admin user ID, format, expiry}` with an HMAC-SHA256 keyed with the deployment's crypt key. The expiry is fixed when the link is issued, from the link lifetime then in force. The token travels only in the `Authorization` header, so it stays out of access logs.

### Settings

A new group `image_upload`, **Image Uploads**, in the MCP Server section of `etc/adminhtml/system.xml`, at default scope only, with defaults in `etc/config.xml`:

| Field | Path | Default | Range |
| --- | --- | --- | --- |
| Upload Link Lifetime (minutes) | `magebit_mcp/image_upload/link_lifetime_minutes` | 30 | 5–120 |
| Maximum Image Size (MB) | `magebit_mcp/image_upload/max_size_mb` | 5 | 1–20 |
| Maximum Image Dimension (px) | `magebit_mcp/image_upload/max_dimension_px` | 3,000 | 500–10,000 |
| JPEG Quality | `magebit_mcp/image_upload/jpeg_quality` | 85 | 60–95 |

`Model/Upload/UploadConfig` reads them. Like `ModuleConfig::getChangeLifetimeSeconds()`, it takes a non-numeric value as the default and a value outside the range as the nearest limit. It is a class of its own, so `ModuleConfig` stays untouched. The lifetime takes effect for links issued afterwards, and the limits and the quality for uploads made afterwards. The quality range keeps out values that show visible artefacts (below 60) or only add bytes (above 95). The size field's comment says that the web server must accept bodies of that size on `/mcp/upload/image`.

**Memory budget.** The file size does not bound the decoded image, so the dimension cap does. On the Budsies build (ImageMagick 7 Q16-HDRI), a decoded RGBA image takes 16 bytes per pixel, and flattening it for JPEG adds a second buffer, of the first frame's canvas. At most D² pixels are decoded and the canvas is at most D × D (see "Processing"), so the pixel cache of one upload needs at most 32 × D² bytes: about 288 MB at the default 3,000 px and about 3.2 GB at the 10,000 px cap. To keep that out of the worker's RAM, the processor bounds Imagick's in-memory pixel cache while it works. MEMORY and MAP are separate allowances in ImageMagick, so setting both to 256 MiB would allow 512 MiB. The processor therefore sets MEMORY to the lesser of its current limit and 256 MiB and MAP to 0, and restores both previous limits in `finally`. Above that, ImageMagick uses its disk pixel cache: a large upload gets slower, but its pixel cache in RAM stays within 256 MiB. This is a budget for the pixel cache, not a guarantee of the worker's total RAM, which also holds PHP, the request body and the encoder. On the local build, a transparent 4,000 × 4,000 PNG flattened to JPEG this way took 1.3 s, with the process's peak RSS rising by about 250 MB. The cap of 10,000 px bounds the disk cache of one upload to about 3.2 GB and its time to what the operator accepts for rare, very large images.

### Endpoint

`Controller/Upload/Image` answers `PUT /mcp/upload/image` on the existing `mcp` route. It is an `HttpPutActionInterface` action exempt from CSRF through `CsrfAwareActionInterface`; the token is its authorization. In order, it:

1. verifies the token and its expiry (401);
2. requires `Content-Length` (411) up to the maximum size (413), and reads at most that many bytes;
3. takes the lock `magebit_mcp_upload_<upload ID>` and refuses a link whose pending file exists (409);
4. processes the image (422 for a file that is not an image or is over a limit; 413 for a result over the size);
5. writes the pending file and runs the cleanup.

It answers JSON: the upload ID, the stored format, the dimensions and the stored size, or the refusal with its limit.

### Processing

`Model/Upload/ImageProcessor`, on Imagick. The module's `composer.json` requires `ext-imagick`, so an install without the extension fails at `composer install` instead of offering a tool whose uploads cannot be processed. Magento lists the extension as optional, so this is a new requirement for every install of the module.


1. `pingImageBlob` reads the dimensions of every frame and the first frame's canvas (`getImagePage()`) without decoding. A frame or a first-frame canvas over the maximum dimension is refused, since flattening for JPEG renders the whole canvas: a small frame on a large canvas would otherwise produce an oversized image. So is a file whose frames together have more pixels than the maximum dimension squared, since `readImageBlob()` decodes every frame before the first is selected. The memory budget therefore holds for animations and offset frames too.
2. Within the memory limits of "Memory budget", `readImageBlob()` decodes the file, and only the first frame is kept. Then `autoOrient()`, conversion to sRGB and `stripImage()`.
3. The format is the link's format, else PNG when the alpha channel has a non-opaque pixel, else JPEG. A transparent image requested as JPEG is flattened on white.
4. The image is compressed as "Compression" describes.
5. A result over the maximum size, or with a side over the maximum dimension, is refused. This final check stays as the guarantee for R10 whatever the input's geometry.

### Compression

- **JPEG** is encoded at the JPEG Quality setting, progressive (`setInterlaceScheme(Imagick::INTERLACE_PLANE)`), with 4:2:0 chroma subsampling set explicitly (`setOption('jpeg:sampling-factor', '4:2:0')`), since ImageMagick keeps 4:4:4 at quality 90 and above.
- Every JPEG is re-encoded this way, also a JPEG upload. The uploaded stream is never reused, since its metadata can sit anywhere in it (between progressive scans, or as a thumbnail in APP0), and only the decoded image is reliably stripped.
- **PNG** is passed through `pngquant --quality=65-90 --skip-if-larger --strip -` with Symfony Process, which `magento/framework` already requires, and a 20-second timeout. Exit code 0 replaces Imagick's PNG with the quantized one, unless the processed image uses transparency and the quantized one has none: `pngquant` can make a small translucent area opaque while the image as a whole stays within its quality range. For that check, the processor decodes the quantized PNG within the same Imagick memory limits and applies its existing transparency test; when the result has lost all transparency, Imagick's PNG is kept without a log entry. With `--skip-if-larger`, `pngquant` itself decides whether the saving justifies the quality loss: it refuses a result that is not sufficiently smaller than its input (exit code 98), even one somewhat smaller. Exit codes 98 and 99 (quality below 65) are ordinary outcomes: they keep Imagick's PNG without a log entry. A missing binary, a timeout or any other exit code keeps it too and logs a warning with the exit code, so an install without `pngquant` still accepts PNGs, only larger. The quality range is fixed; only the JPEG quality is a setting.

### Pending storage and cleanup

`Model/Upload/PendingUploads`. No table or sidecar is used.

- **Name.** An accepted upload is stored as `pub/media/mcp/pending/<2 chars>/<2 chars>/<name>.jpg|png`, where the name is an HMAC of the upload ID and the Admin user ID. Another user's upload ID therefore finds nothing, and a file for the name means that the link is used. Media is shared between application containers, while `var/` may not be.
- **Cleanup.** Each accepted upload deletes the pending files older than a fixed 180 minutes: the highest link lifetime (120) plus `ModuleConfig::MAX_CHANGE_LIFETIME_MINUTES` (60). Fixed values are used because links and pending changes keep the expiry they were issued with, and lowering a setting affects only later ones. So no file goes while something can use it:
  - a link expires at most 120 minutes after it was issued, so its file still marks it as used until then;
  - a preview takes only uploads younger than the link lifetime, and its pending change expires at most 60 minutes later.

  This walks the pending directory, which holds only recent uploads. It needs no cron, much as `ChangePlanner` deletes expired changes when it plans a new one.

### Contract for modules

`Api/ImageUploadsInterface`, with the preference `Model/Upload/ImageUploads` in `etc/di.xml`:

- `find(string $uploadId, int $adminUserId): ?array` returns null for an unknown upload or another user's, else `path` (relative to the media directory), `format`, `size`, `uploaded_at` (the file's modification time) and `usable`: whether the upload is younger than the current link lifetime. A preview refuses an upload that is not usable and asks for a new one.
- `copyToApplied(string $pendingPath): string` copies the file to `pub/media/mcp/applied/<2 chars>/<2 chars>/<name>` unless that file exists, and returns `/mcp/applied/...`, the media-relative form that image rows store. It throws a `LocalizedException` when the pending file is gone, so the apply rolls back and staff preview again. It never moves the pending file, so a rolled-back apply loses nothing.

A module that keeps the image in permanent storage of its own, such as a product's media gallery, copies the pending file there directly at apply time and does not call `copyToApplied()`, so no unused second copy is made. It too leaves the pending file in place for the cleanup. The module's payload carries the pending path from its preview.

## Risks / Trade-offs

- [Pending uploads are public under `pub/media` until cleanup.] Their names are unguessable HMACs. → They change nothing on their own and are deleted after 180 minutes, at a later upload.
- [Cleanup runs only when someone uploads.] The uploads before a quiet period stay until the next upload. → That is at most a few batches of files within the size limit.
- [An apply that copies a file and then rolls back leaves the copy in `mcp/applied/`.] → Such failures are rare, and removing these copies safely would need file tracking, which costs more than the files.
- [Applied copies are never deleted.] → A revert can show them again; the volume is small.
- [A link needs no permission of the module that will use the image.] A user with only the tool's permission and changes allowed can store pending files. → They are unusable without the module's preview permissions and are deleted after 180 minutes.
- [Every install of the module now needs the `imagick` extension, also one that never uploads images.] → The Budsies runtime image has it, and task 1.0 checks the image the production build runs Composer in. A requirement checked by Composer is simpler than an availability check in the tool and the endpoint.
- [Raising the size setting above the web server's body limit makes larger uploads fail before Magento.] → The field's comment and `docs/AGENTS.md` say to raise both.
- [An already compressed JPEG can be stored somewhat larger than uploaded, for example one saved at a quality below the setting.] → Accepted: the stored file is still within the maximum size, and reusing the uploaded stream safely would need a full JPEG metadata stripper of our own.
- [A PNG can be stored larger than uploaded, when `pngquant` does not quantize it (quality not reached, saving too small, or the binary missing) and the upload was compressed better than Imagick compresses.] → Accepted: rare, and still within the maximum size. Imagick's PNG was the same size as the upload or smaller on the measured files, and storing every smaller `pngquant` result would trade quality for savings that `pngquant` judges too small.
- [A quantized PNG that keeps some transparency can still have made other translucent pixels opaque.] → Accepted: only a complete loss of transparency is checked, since comparing alpha pixel by pixel would second-guess `pngquant`'s own quality measure.
- [`pngquant` runs in its own process, outside the Imagick memory budget, and takes longer on large images.] → It sees the image only after the size and dimension checks; the timeout bounds the time, and a timeout keeps Imagick's PNG.
- [A pixel cache above 256 MiB, about 2,900 px with a JPEG flatten, goes to ImageMagick's disk cache.] Such an upload is slower and needs up to about 3.2 GB of temporary disk at the 10,000 px cap. → The pixel cache in RAM stays bounded; staff images are rarely that large.

## Migration Plan

1. Make sure the `imagick` PHP extension is installed wherever Composer and Magento run; `composer install` refuses the module without it. Deploy with `setup:upgrade`; the new resource and settings appear. No schema change.
2. Grant `Magebit_Mcp::tool_media_image_upload_link` to the roles that upload images.
3. Make sure the web server and load balancer accept bodies up to the maximum image size on `/mcp/upload/image`.
4. Optionally install `pngquant` on the application servers, so that PNG uploads are quantized; the Budsies image already has it.

Rollback: deploy the previous release. Pending and applied files stay in media.
