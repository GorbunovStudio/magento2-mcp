# Tasks

Unit tests and PHPStan run in a Magento project that has this branch installed as `magebitcom/magento2-mcp-module`, as in `i-37398-change-flow`: `vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist <module-path>/Test/Unit` and `vendor/bin/phpstan analyse <module-path> -c <module-path>/phpstan.neon`. In the Budsies store, this branch is installed by the upload task of `i-37402-magento-mcp-customizations`, which also removes the store's own copy of this code. The code and its tests come from `Budsies_Mcp` (`Model/Upload/`, `Controller/Upload/Image`, `Model/Tool/CustomizationImageUploadLink`), renamed into this module's namespaces.

## 1. Settings, token, processing and storage

- [ ] 1.1 Add the **Image Uploads** group with its three fields to `etc/adminhtml/system.xml`, their defaults to `etc/config.xml`, and `Model/Upload/UploadConfig` as design.md describes. Unit tests: each getter for an unset value, a configured value, values below and above the range, and a non-numeric value.
- [ ] 1.2 Add `Model/Upload/UploadToken` and `Model/Upload/ImageProcessor`, reading the limits from `UploadConfig`. Unit tests with small generated images:
  - token signature, expiry and tampering;
  - a refusal over the maximum dimension read before decoding, for the default and a configured limit, and a frame over it in an animation;
  - EXIF orientation applied and metadata stripped (no EXIF, XMP or GPS left);
  - JPEG at quality 90 for an opaque PNG, PNG for a transparent one, and the requested format, with a transparent image requested as JPEG flattened on white;
  - the first frame of an animation;
  - a processed result over the maximum size refused.
- [ ] 1.3 Add `Model/Upload/PendingUploads`, `Api/ImageUploadsInterface` and `Model/Upload/ImageUploads` with the preference. Unit tests, with files aged through their modification time:
  - the name for another Admin user differs, and `find()` returns nothing for it;
  - `find()` with `usable` before and after the link lifetime;
  - cleanup deleting only pending files older than 180 minutes, whatever the configured lifetimes are, and never touching `mcp/applied/`;
  - `copyToApplied()` copying to `mcp/applied/`, keeping the pending file, leaving an existing copy unchanged, and throwing when the pending file is gone.

## 2. Endpoint and tool

- [ ] 2.1 Add `Controller/Upload/Image` as design.md describes. Unit tests: a missing, invalid or expired token; a reused link; missing `Content-Length`; a body over the configured maximum size; a non-image; and the success response with ID, format, dimensions and size, the file under `mcp/pending/` and the cleanup run.
- [ ] 2.2 Add `Tool/Media/ImageUploadLink` (`media.image.upload_link`) with `Magebit_Mcp::tool_media_image_upload_link`, its `ToolRegistry` entry and the `media` domain label. Unit tests: 1–10 uploads and the expiry from the configured lifetime; per entry the URL, expiry and command `curl -sS --globoff -T "$FILE" -H 'Authorization: Bearer <token>' '<url>'` with no client text; `jpeg` and `png` accepted and another format refused; `WriteMode::WRITE`; and the audit summary with the count and IDs but no token.
- [ ] 2.3 Check that `bin/magento magebit:mcp:tools:validate-acl` passes and that `magebit:mcp:tools:list` shows `media.image.upload_link` as a write tool.

## 3. Documentation

- [ ] 3.1 Add the tool, the endpoint, the three settings and the body size requirement to `README.md`. Describe using an upload in a module's preview and apply (`find()`, `usable`, the pending path in the payload, `copyToApplied()`) with a short example in `docs/EXTENDING.md`. Add the body size check for `/mcp/upload/image` to `docs/AGENTS.md`. Check that the example's class and method names match the code.

## 4. Checks

- [ ] 4.1 Run the module's PHPStan and the new unit tests in the store project; both pass apart from the baseline failures recorded in `i-37395-oauth-changes`.
- [ ] 4.2 In the local store, with the store's consumer installed: in the Admin, check that the Image Uploads group shows at default scope only. Get three links and upload with the returned commands from the local shell, with `FILE` set to a JPEG photo with EXIF and GPS data named with spaces, a quote and brackets; a transparent PNG; and an image over 3,000 px. Check the refusal, `identify -verbose` on the stored files (no metadata, expected format), and that the web server access log holds no token. Set the maximum dimension to 4,000 px and check that a 3,500 px image is accepted; set it back. Check that a connection without changes allowed is refused.
