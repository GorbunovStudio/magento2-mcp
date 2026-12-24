# Proposal

## Why

MCP clients cannot send an image to Magento through a tool call without the bytes passing through the model, which is slow, costly and often refused by the client. The Budsies store needs staff to set product customization images from Claude Code, OpenCode, Cursor, the ChatGPT desktop app, Claude web and ChatGPT web (#37402). It needs a short-lived, single-use upload link that the client's own shell or sandbox uses with `curl`. Nothing about such an upload is specific to customizations: any module's preview tool can use an uploaded image later. So the upload belongs with the change flow it feeds, and a module only consumes uploads in its own preview.

## What Changes

- **`media.image.upload_link`.** A new write tool. For 1 to 10 uploads it returns an upload ID, the upload URL, a ready `curl` command and an expiry. Each link is tied to the calling Admin user and accepts one image.
- **`PUT /mcp/upload/image`.** A new endpoint on the module's `mcp` route. It is authorized by the link's signed token in the `Authorization` header and accepts one image per link. It checks the size and dimensions, and stores a processed, compressed copy: upright, in sRGB, without metadata, as a progressive JPEG with 4:2:0 chroma subsampling, or as PNG when the image is transparent or the link asks for it. A PNG is quantized with `pngquant` where the server has it. A JPEG upload that re-encoding would make larger is stored as uploaded, without its metadata.
- **Pending uploads.** Accepted images wait under `pub/media/mcp/pending/` and change nothing on their own. Uploads that no link and no pending change can still use are deleted at a later upload.
- **A contract for modules.** A module's preview finds an upload of the calling user by its ID and learns whether it is still usable. Its handler copies the file to `pub/media/mcp/applied/` when it applies the change; applied copies are never deleted, so reverts keep their files.
- **Settings.** A new **Image Uploads** group in Stores > Configuration > Magebit > MCP Server: **Upload Link Lifetime (minutes)** (30 by default), **Maximum Image Size (MB)** (5), **Maximum Image Dimension (px)** (3,000, at most 4,000 so that processing stays within a bounded working set) and **JPEG Quality** (82).
- A new ACL resource, `Magebit_Mcp::tool_media_image_upload_link`.
- The module's `composer.json` requires the `imagick` PHP extension (`ext-imagick`), which processing needs.

## Capabilities

### New Capabilities

- `image-upload`: Uploading images to Magento outside MCP calls: upload links, the upload endpoint, image processing, the limits and lifetime settings, pending uploads with their cleanup, and the contract through which modules use an upload.

### Modified Capabilities

None.

## Impact

- Code: `composer.json` (`ext-imagick`), `Tool/Media/ImageUploadLink`, `Controller/Upload/Image`, `Model/Upload/` (token, processor, configuration, pending storage and cleanup), `Api/ImageUploadsInterface` with its implementation, `etc/acl.xml`, `etc/di.xml`, `etc/adminhtml/system.xml`, `etc/config.xml`. No table.
- Behaviour of existing tools: unchanged. The tool uses the existing write gate and per-call permission checks.
- Upstream: new files plus additions to `etc/` and the documentation, with no change to existing classes.
- Operations: every environment that runs `composer install` or the module needs the `imagick` extension, and the web server and load balancer must accept request bodies up to the maximum image size on `/mcp/upload/image`. The `pngquant` binary is optional: without it PNG uploads are stored without quantization. The Budsies runtime image has it.
- Docs: `README.md` (tool, endpoint, settings, body size, the Imagick requirement, optional `pngquant`), `docs/EXTENDING.md` (using an upload in a preview and apply) and `docs/AGENTS.md` (the body size check).
- First consumer: the option value image preview of `Budsies_Mcp` (change `i-37402-magento-mcp-customizations` in the Magento repository), which moves its own upload code here.
