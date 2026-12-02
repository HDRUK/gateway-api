# Image upload validation (team logos and collection images)

Team logos (`entity_flag=teams-media`) and collection images (`entity_flag=collections-media`) are checked for size after the malware scan, in `ScanFileUpload::validateImage()`. Images must be at least **300px wide by 300px high**, and any aspect ratio is accepted.

Experiment images (`experiments-media`) and document uploads (DAR, DUR, datasets, document exchange) don't go through this check.

## Outcome

-   **At or above the minimum:** the image is copied to media storage, the entity's `team_logo` or `image_link` is updated, and the upload is `PROCESSED` with a null `error`.
-   **Below the minimum:** the upload is `FAILED`, the entity is unchanged, and `error` tells the user the minimum size, which is built from config, so it always matches the values being enforced.

## Configuration

`config/image_uploads.php`:

| Key      | Env var                         | Default |
| -------- | ------------------------------- | ------- |
| `width`  | `UPLOAD_MAX_IMAGE_PIXEL_WIDTH`  | 300     |
| `height` | `UPLOAD_MAX_IMAGE_PIXEL_HEIGHT` | 300     |

Despite the `MAX` in their names, these env vars set the **minimum** dimensions.

## Keep in step with gateway-web

gateway-web checks the same minimum before uploading, in `src/utils/imageValidation.ts` (`validateImageDimensions`), and the forms show it in their help text (`imageDimensionsError`, `addImagesInfo`). If you change the limits, change them in both places, or the frontend will accept images that the API then rejects.

## History

Before GAT-8666 the minimum was 600×300, and images narrower than 2:1 got a warning (`UPLOAD_IMAGE_ASPECT_RATIO`, now removed).

Tests: `tests/Feature/UploadTest.php` (`team_logo` and `collection_image` cases).
