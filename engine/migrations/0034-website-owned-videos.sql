-- The website may also own prepared MP4 and WebM videos; every other ownership rule is unchanged.
ALTER TABLE cms_media
    DROP CONSTRAINT cms_media_website_image_check,
    ADD CONSTRAINT cms_media_website_media_check CHECK (owner_record_id IS NOT NULL OR declared_type IN ('image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm'));

ALTER TABLE cms_media_upload_sessions
    DROP CONSTRAINT cms_media_upload_website_image_check,
    ADD CONSTRAINT cms_media_upload_website_media_check CHECK (owner_record_id IS NOT NULL OR declared_type IN ('image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm'));
