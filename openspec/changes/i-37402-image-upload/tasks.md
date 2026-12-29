# Tasks

Unit tests and PHPStan run in a Magento project that has this branch installed as `magebitcom/magento2-mcp-module`, as in `i-37398-change-flow`: `vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist <module-path>/Test/Unit` and `vendor/bin/phpstan analyse <module-path> -c <module-path>/phpstan.neon`. In the Budsies store, this branch is installed by the upload task of `i-37402-magento-mcp-customizations`, which also removes the store's own copy of this code. The code and its tests come from `Budsies_Mcp` (`Model/Upload/`, `Controller/Upload/Image`, `Model/Tool/CustomizationImageUploadLink`), renamed into this module's namespaces.

## 1. Settings, token, processing and storage

- [ ] 1.0 Add `"ext-imagick": "*"` to `require` in `composer.json`. In the store, check that `composer update magebitcom/magento2-mcp-module` and `composer install` pass in the app container and in the image where the production build runs Composer.
- [x] 1.1 Add the **Image Uploads** group with its three fields to `etc/adminhtml/system.xml`, their defaults to `etc/config.xml`, and `Model/Upload/UploadConfig` as design.md describes. Unit tests: each getter for an unset value, a configured value, values below and above the range (the dimension clamped to 500 and 10,000), and a non-numeric value.
- [x] 1.2 Add `Model/Upload/UploadToken` and `Model/Upload/ImageProcessor`, reading the limits from `UploadConfig`, with the frame-area check and the Imagick resource limits of design.md. Unit tests with small generated images:
  - token signature, expiry and tampering;
  - a refusal over the maximum dimension read before decoding, for the default and a configured limit, and a frame over it in an animation;
  - an animation whose frames are each within the limit but together exceed the maximum dimension squared refused before decoding;
  - a 200 × 100 frame on a 3,100 × 500 canvas refused by the canvas check before decoding;
  - both previous limits restored after processing, also after a refusal;
  - EXIF orientation applied and metadata stripped (no EXIF, XMP or GPS left);
  - JPEG for an opaque PNG, PNG for a transparent one, and the requested format, with a transparent image requested as JPEG flattened on white;
  - the first frame of an animation;
  - a processed result over the maximum size refused.
- [x] 1.3 Add `Model/Upload/PendingUploads`, `Api/ImageUploadsInterface` and `Model/Upload/ImageUploads` with the preference. Unit tests, with files aged through their modification time:
  - the name for another Admin user differs, and `find()` returns nothing for it;
  - `find()` with `usable` before and after the link lifetime;
  - cleanup deleting only pending files older than 180 minutes, whatever the configured lifetimes are, and never touching `mcp/applied/`;
  - `copyToApplied()` copying to `mcp/applied/`, keeping the pending file, leaving an existing copy unchanged, and throwing when the pending file is gone.

## 2. Endpoint and tool

- [x] 2.1 Add `Controller/Upload/Image` as design.md describes. Unit tests: a missing, invalid or expired token; a reused link; missing `Content-Length`; a body over the configured maximum size; a non-image; and the success response with ID, format, dimensions and size, the file under `mcp/pending/` and the cleanup run.
- [x] 2.2 Add `Tool/Media/ImageUploadLink` (`media.image.upload_link`) with `Magebit_Mcp::tool_media_image_upload_link`, its `ToolRegistry` entry, the `media` domain label, and the generic description of design.md, written anew rather than copied from the store's tool. Unit tests: 1–10 uploads and the expiry from the configured lifetime; per entry the URL, expiry and command `curl -sS --globoff -T "$FILE" -H 'Authorization: Bearer <token>' '<url>'` with no client text; `jpeg` and `png` accepted and another format refused; `WriteMode::WRITE`; the audit summary with the count and IDs but no token; and a description that names no customization and no limit.
- [x] 2.3 Check that `bin/magento magebit:mcp:tools:validate-acl` passes and that `magebit:mcp:tools:list` shows `media.image.upload_link` as a write tool.

## 3. Documentation

- [x] 3.1 Add the tool, the endpoint, the three settings, the `imagick` requirement and the body size requirement to `README.md`. Describe using an upload in a module's preview and apply (`find()`, `usable`, the pending path in the payload, `copyToApplied()` or a direct copy into the module's own permanent storage) with a short example in `docs/EXTENDING.md`. Add the body size check for `/mcp/upload/image` to `docs/AGENTS.md`. Check that the example's class and method names match the code.

## 4. Checks

- [x] 4.1 Run the module's PHPStan and the new unit tests in the store project; both pass apart from the baseline failures recorded in `i-37395-oauth-changes`.
- [x] 4.2 In the local store, with the store's consumer installed: in the Admin, check that the Image Uploads group shows at default scope only. Get links and upload with the returned commands from the local shell, with `FILE` set to a JPEG photo with EXIF and GPS data named with spaces, a quote and brackets; a transparent PNG; and an image over 3,000 px. Check the refusal, that a GIF with a 200 × 100 frame on a 3,100 × 500 canvas is refused, `identify -verbose` on the stored files (no metadata, expected format), and that the web server access log holds no token. Set the maximum dimension to 4,000 px; check that a 3,500 px image is accepted, and that a transparent 4,000 × 4,000 PNG uploaded with a `jpeg` link is stored as a JPEG on white, logging Imagick's MEMORY and MAP resource use right after flattening (MEMORY at most 256 MiB, MAP zero) and the process's peak RSS, and note the time taken. Set it back. Check that a connection without changes allowed is refused.

## 5. Compression

- [x] 5.1 Add **JPEG Quality** (`jpeg_quality`) to the Image Uploads group in `etc/adminhtml/system.xml` with a comment giving the default and the range, its default 85 in `etc/config.xml`, and `UploadConfig::getJpegQuality()` clamped to 60–95. Unit tests: an unset value, a configured value, values below and above the range, and a non-numeric value.
- [x] 5.2 In `ImageProcessor`, add the compression of design.md: JPEG at `getJpegQuality()`, progressive, with 4:2:0 set explicitly, for every stored JPEG; and `pngquant` on PNG output with its exit codes, a timeout and a warning log for failures only. Take the `pngquant` binary name as a constructor argument defaulting to `pngquant`, so tests can name a missing binary or a stand-in script. Update the class description. Unit tests with small generated images:
  - the configured quality, progressive and 2x2 sampling on a JPEG made from an opaque PNG, also at quality 90;
  - a JPEG upload saved at quality 70 with EXIF and GPS data stored re-encoded at the configured quality, progressive, with 2x2 sampling and no metadata;
  - a transparent gradient PNG, where `pngquant` is installed: the stored file is `pngquant`'s palette PNG with its transparency;
  - stand-in binaries exiting 98 and 99: the upload accepted, Imagick's PNG stored, nothing logged;
  - a missing `pngquant` binary: the upload accepted, Imagick's PNG stored and a warning logged.
- [x] 5.3 Describe the compression, the **JPEG Quality** setting and the optional `pngquant` binary in `README.md` next to the upload description and the `imagick` requirement.
- [x] 5.4 Run the module's PHPStan and unit tests as in 4.1. In the local store, upload with the tool's links: a 1,500 × 1,500 JPEG and a transparent PNG from the store's media, and an opaque PNG photo. Check with `identify -verbose` that the stored JPEGs carry no metadata, that the stored JPEGs are progressive at quality 85 with 2x2 sampling, and whether the PNG was quantized (a palette PNG with transparency) or kept by `pngquant`'s decision. Set the JPEG quality to 90, check the photo again, and set it back. Note the uploaded and stored sizes, and the time of a transparent 4,000 × 4,000 PNG upload with the maximum dimension at 4,000 px.
- [x] 5.5 In `ImageProcessor`, keep Imagick's PNG when the processed image uses transparency and `pngquant`'s result decodes without any, as design.md describes, without logging. Unit tests with stand-in binaries that exit 0: an opaque output for a transparent image, without a requested format and with `png` requested, keeps Imagick's PNG with its alpha and logs nothing; a transparent output for a transparent image is stored; an opaque output for an opaque image requested as `png` is stored.
