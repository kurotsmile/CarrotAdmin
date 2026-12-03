# AGENTS.md - CarrotAdmin

Read this before editing `/Volumes/htdocs/CarrotAdmin`.

## HeartbeatPlay app UI labels

- The `Country > HeartbeatPlay - App` tab manages Android UI labels separately from the shared `text_label` system.
- App key registry: `music_app_lang_key`. App translations: `music_app_lang_label`.
- The full manifest is `/Volumes/htdocs/CarrotMusic/app-ui-labels.json`; sync must reactivate present keys and mark absent keys `unused`, never hard-delete them automatically.
- All MySQL schema changes must remain in `install.php` and `includes/schema.php`. Do not add runtime schema creation to admin pages or CarrotMusic API routes.
- Preserve the existing `Country > Nhãn đa ngôn ngữ` behavior because `text_label` is shared by the Carrot ecosystem.
- Do not sync or deploy production data unless the user explicitly requests it.

Follow the workspace-level `/Volumes/htdocs/AGENTS.md` rules for all other work.
