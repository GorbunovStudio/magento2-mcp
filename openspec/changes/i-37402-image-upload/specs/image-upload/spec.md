# Spec Delta

## Purpose

Lets staff send images from any MCP client to Magento without the image bytes passing through the model: a short-lived, single-use upload link per image, an endpoint that checks and processes the image, and pending uploads that a module's preview can take and its apply can keep.

## ADDED Requirements

### Requirement: Upload links
`media.image.upload_link` SHALL return, for 1 to 10 uploads, an upload ID, an upload URL, a ready `curl` command and an expiry after the upload link lifetime. Each link SHALL be tied to the calling Admin user and accept one upload. An upload can request `jpeg` or `png`. The tool SHALL change no store data.

#### Scenario: Three links
- **WHEN** staff ask for three upload links
- **THEN** the result has three upload IDs, each with a URL, a `curl` command that sends the file with its token in an `Authorization` header, and an expiry

#### Scenario: Eleven uploads
- **WHEN** staff ask for eleven upload links
- **THEN** the call fails validation

### Requirement: Upload links need write access
Issuing upload links SHALL count as a write: it SHALL be refused on a server or connection without changes allowed. It SHALL require the tool's own MCP permission.

#### Scenario: Read-only connection
- **WHEN** a connection without changes allowed asks for upload links
- **THEN** the call is refused, and no link is issued

#### Scenario: Role without the tool permission
- **WHEN** a user whose role lacks `Magebit_Mcp::tool_media_image_upload_link` asks for upload links
- **THEN** the call is refused for the missing permission

### Requirement: Upload commands contain no client text
The `curl` command SHALL take the local file path from a shell variable the agent sets, and SHALL turn off curl's URL globbing. It SHALL contain only the token and URL that Magento generated, as literal arguments.

#### Scenario: File name with spaces, quotes and brackets
- **WHEN** the agent uploads `my "cat" [1].png` with the returned command
- **THEN** curl sends that file as is, and no part of the name is run or expanded

### Requirement: Upload endpoint accepts one checked image per link
`PUT /mcp/upload/image` SHALL accept an image whose valid, unexpired, unused token comes in the `Authorization: Bearer` header. It SHALL refuse a missing or invalid token, an expired or used link, a request without `Content-Length`, a body over the maximum image size, a file that is not an image, and an image over the maximum dimension on its longest side. An accepted upload SHALL change no store data on its own.

#### Scenario: Accepted upload
- **WHEN** a client sends a 2 MB photo with a valid token
- **THEN** the response gives the upload ID, the stored format, the dimensions and the stored size

#### Scenario: Reused link
- **WHEN** a client sends a second file with a token that has already been used
- **THEN** the upload is refused and the first file stays as stored

#### Scenario: Too large
- **WHEN** with the default settings the body is over 5 MB or the image is wider or taller than 3,000 px
- **THEN** the upload is refused with the limit, and nothing is stored

#### Scenario: Token not logged
- **WHEN** an upload is made
- **THEN** the token does not appear in the request URL

### Requirement: Upload lifetime, limits and JPEG quality are Admin settings
The upload link lifetime (5 to 120 minutes, 30 by default), the maximum image size (1 to 20 MB, 5 by default), the maximum image dimension (500 to 10,000 px, 3,000 by default) and the JPEG quality (60 to 95, 85 by default) SHALL be store-wide settings in the MCP Server configuration. A value outside a range SHALL count as the nearest limit. A link SHALL keep the expiry it was issued with, and the limits and the quality SHALL apply to uploads made after they are changed.

#### Scenario: Changed lifetime
- **WHEN** an admin sets the link lifetime to 60 minutes and staff then ask for a link
- **THEN** the link expires about 60 minutes ahead

#### Scenario: Changed limits
- **WHEN** an admin sets the maximum size to 10 MB and the maximum dimension to 4,000 px
- **THEN** an 8 MB photo of 3,500 px is accepted, and a 4,500 px image is refused with the 4,000 px limit

#### Scenario: Changed JPEG quality
- **WHEN** an admin sets the JPEG quality to 90 and a PNG photo without transparency is then uploaded
- **THEN** the stored JPEG is encoded at quality 90

### Requirement: Stored images are processed
The endpoint SHALL store a processed copy of each accepted image: oriented by its EXIF orientation, in sRGB, without metadata, as JPEG, or as PNG when the image uses transparency, unless the link requested a format. A processed file over the maximum image size, or with a side over the maximum dimension, SHALL be refused.

#### Scenario: Largest transparent image requested as JPEG
- **WHEN** the maximum dimension is 4,000 px and a transparent 4,000 × 4,000 PNG is uploaded with a link that requested `jpeg`
- **THEN** the stored file is a JPEG flattened on white, Imagick's MEMORY use stays within 256 MiB and its MAP use stays at zero

#### Scenario: Small frame on a large canvas
- **WHEN** with the default settings a GIF has one 200 × 100 frame on a 3,100 × 500 canvas
- **THEN** the upload is refused with the 3,000 px limit before the image is decoded, and nothing is stored

#### Scenario: Animation with many frames
- **WHEN** an animation's frames are each within the maximum dimension but together have more pixels than the maximum dimension squared
- **THEN** the upload is refused with the limit before the frames are decoded

#### Scenario: Photo with EXIF data
- **WHEN** a JPEG photo with camera, GPS and orientation metadata is uploaded
- **THEN** the stored JPEG is upright and carries none of that metadata

#### Scenario: PNG with transparency
- **WHEN** a PNG with transparent pixels is uploaded without a requested format
- **THEN** the stored file is a PNG with its transparency

#### Scenario: Opaque PNG
- **WHEN** a PNG without transparent pixels is uploaded without a requested format
- **THEN** the stored file is a JPEG

#### Scenario: Requested format
- **WHEN** the link requested `png` for an opaque photo
- **THEN** the stored file is a PNG

### Requirement: Stored JPEGs are compressed
Every stored JPEG, a JPEG upload included, SHALL be encoded from the processed image: progressive, with 4:2:0 chroma subsampling, at the configured JPEG quality. A stored JPEG MAY be larger than the upload, within the maximum image size.

#### Scenario: Photo re-encoded
- **WHEN** with the default settings a PNG photo without transparency is uploaded
- **THEN** the stored file is a progressive JPEG at quality 85 with 4:2:0 subsampling

#### Scenario: Already compressed JPEG
- **WHEN** with the default settings a JPEG saved at quality 70 with EXIF and GPS data is uploaded
- **THEN** the stored file is a progressive JPEG at quality 85 with 4:2:0 subsampling and none of that metadata, whatever its size relative to the upload

### Requirement: Stored PNGs are quantized when pngquant accepts the result
A PNG SHALL be passed to `pngquant` with a quality range and `--skip-if-larger` when the server has the binary, and its result SHALL be stored, unless the image uses transparency and the result has none. In that case, when `pngquant` declines or fails, or when it is missing, the unquantized PNG SHALL be stored and the upload SHALL still be accepted, within the maximum image size.

#### Scenario: Transparent PNG quantized
- **WHEN** a transparent PNG illustration is uploaded on a server with `pngquant`, and `pngquant` returns a quantized result that keeps transparency
- **THEN** the stored PNG is that palette image, with its transparency

#### Scenario: Quantization loses all transparency
- **WHEN** an opaque illustration with a small translucent area is uploaded, without a requested format or with a link that requested `png`, and `pngquant` returns a fully opaque result
- **THEN** the upload is accepted, the stored PNG is Imagick's PNG with the translucent area, and no warning is logged

#### Scenario: pngquant declines
- **WHEN** `pngquant` exits because the quality range was not reached or the result is not sufficiently smaller
- **THEN** the upload is accepted, the stored PNG is Imagick's PNG, and no warning is logged

#### Scenario: Without pngquant
- **WHEN** a transparent PNG is uploaded on a server without `pngquant`, or `pngquant` fails
- **THEN** the upload is accepted, the stored PNG is Imagick's PNG, and a warning is logged

### Requirement: Modules use uploads of the calling user
A module SHALL find a pending upload only by its upload ID together with the Admin user it was issued to, and SHALL learn whether the upload is still younger than the link lifetime. When a module asks for an applied copy, the file SHALL be copied to the applied images folder, never moved or overwritten, and the request SHALL fail when the pending file is gone. A module with permanent storage of its own MAY copy the pending file there instead. Applied copies SHALL NOT be deleted.

#### Scenario: Another user's upload
- **WHEN** a module looks up an upload ID issued to another Admin user
- **THEN** it finds nothing

#### Scenario: Old upload
- **WHEN** a module looks up an upload older than the link lifetime
- **THEN** the upload is reported as no longer usable

#### Scenario: Applied copy
- **WHEN** a module's apply asks for an applied copy of an upload
- **THEN** the image is copied to `pub/media/mcp/applied/`, the pending file stays in place, and the copy stays after the pending file is cleaned up

### Requirement: Unused pending uploads are deleted
Pending uploads SHALL be deleted once they are older than 180 minutes, the highest link lifetime plus the highest pending change lifetime, so neither a pending change nor a still-valid link can depend on them, whatever the settings were changed to.

#### Scenario: Upload never applied
- **WHEN** a pending upload is older than 180 minutes and another upload is made
- **THEN** the old pending file is gone

#### Scenario: Lifetimes lowered after a preview
- **WHEN** staff upload a file with a 30-minute link and preview it with a 15-minute change lifetime, an admin lowers the lifetimes to 5 and 1 minutes, and another upload is made 7 minutes later
- **THEN** the first file stays, the preview can still be applied, and the first link still refuses a second upload
