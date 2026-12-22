# Contract: File Uploads

Attachments on tickets and replies. End-to-end: client upload → MIME validation → storage under a protected directory → token-gated serving → eventual retention cleanup.

> Touch this contract before changing allowed file types, where files are stored, how they're served, or retention.

---

## Storage

| | Value |
|---|---|
| Directory | `wp-content/uploads/swh-helpdesk/` |
| Protection | `.htaccess` with `Deny from all` (Apache) — direct URL access returns 403 |
| Filenames | Stored as `<sanitized stem>-<16 lower-case hex from random_bytes(8)><ext>` since 4.2.2 (`swh_unique_upload_name()`, the `unique_filename_callback`; a 250-character stem is shortened so the name fits 255 bytes; after 5 name clashes it falls back to `wp_unique_filename()`). The original name is kept in `_swh_attachment_orignames` / `_swh_reply_orignames` and is the label everywhere. Files stored before 4.2.2 keep their names. |
| Attachment posts | Standard WP attachment CPT (`attachment` post type, `post_parent` = ticket ID) |
| Per-ticket meta | `_ticket_attachments` on the ticket — array of file URLs (root-level attachments). See `data-dictionary.md` for the canonical shape. |

Files are never served by direct URL. All downloads go through the proxy described below.

---

## Allowed MIME types

| Default | Filter |
|---|---|
| `jpg`, `jpeg`, `jpe`, `png`, `gif`, `pdf`, `doc`, `docx`, `txt` | `swh_allowed_file_types` |

Both extension and MIME are validated by WP's `wp_handle_upload` flow. Custom code adding to the list **must** add both the extension and the matching MIME — adding only an extension would let WP reject the upload at the MIME check.

---

## Size limits

| Limit | Source | Default |
|---|---|---|
| Per-file | `swh_max_upload_size` setting | 5 MB |
| Per-submission count | `swh_max_upload_count` setting | 5 (0 = unlimited) |
| PHP `upload_max_filesize` | server | must be ≥ `swh_max_upload_size` |
| PHP `post_max_size` | server | must be ≥ `swh_max_upload_size` × `swh_max_upload_count` |

Enforced client-side in JS (XHR progress; pre-upload size check) **and** server-side in the upload handler. Server-side is authoritative.

---

## Upload flow

One implementation, two modes: `swh_store_files( $files, $mode, $orig_names, $rejected )` stores every file the plugin accepts. `upload` mode (`wp_handle_upload()`) is for `$_FILES` entries, and `swh_handle_multiple_uploads()` is that mode after `swh_normalize_files_array()`. `sideload` mode (`wp_handle_sideload()`) is for files the plugin wrote to a temporary path itself. Count, size and type checks, stored names, directory and directory protection are the same in both. The type list is `swh_allowed_upload_mimes()`.

Inbound email files go through `swh_inbound_store_attachments()` (v4.3+): one `sideload` call per file, so each refusal gets its own reason (`size`, `count`, `type`, `save`, or `decode` from parsing). The sent content type is ignored, control characters are removed from the name, and every temp file is deleted, stored or not.

The inbound size limit for one file is checked twice: on the encoded length before decoding (`swh_inbound_parse_attachments()`), and on the decoded bytes in `swh_store_files()`. The whole request is limited by PHP's `post_max_size`, not `upload_max_filesize`. Stored files are linked to the reply through `_attachments` and `_swh_reply_orignames`; if the reply is not saved, they are deleted.

### Submission form

1. Client drops or selects files.
2. JS validates extension + size per file. Over-limit files highlighted; submit blocked.
3. On submit, `multipart/form-data` POST with files in `swh_attachments[]`.
4. Server handler: nonce check → rate-limit check → anti-spam check → `wp_handle_upload` per file → extension check via allowed list → attach as WP attachment.
5. Attachment IDs appended to `_ticket_attachments` meta on the new ticket.

### Portal reply

Same flow, scoped to the authenticated ticket. Reply attachment URLs are stored on the comment as `_attachments` comment meta (array).

`swh_handle_multiple_uploads()` counts refused files by reason (`size`, `count`, `other`) in its fourth parameter. `swh_upload_rejection_message()` turns the counts into the text shown to the client. A file above PHP's own upload limit counts as `size`.

If a reply cannot be saved, this request's uploaded files are deleted with `swh_discard_uploads()`. This holds for the classic portal, portal v2, the inbox drawer and the ticket editor. The email to staff carries the text and no file links. A reply whose `_attachments` link cannot be stored is deleted and counts as not saved.

### Admin ticket editor

Staff can upload attachments via the standard WP media uploader; they're attached to the ticket post (`post_parent`).

---

## Serving

`swh_serve_file()` — defined in `includes/class-ticket.php`, registered on `init` priority 1. Takes no arguments; reads `$_GET['swh_file']`, `$_GET['swh_ticket']`, and `$_GET['token']` directly.

Validation sequence:

1. All three query params (`swh_file`, `swh_ticket`, `token`) must be present and non-empty.
2. Sanitize filename via `sanitize_file_name()`.
3. Confirm ticket exists and is `helpdesk_ticket`. A missing file answers 404 "File not found." So does a file that belongs to another ticket, but only for token users and technicians restricted to assigned tickets; other staff skip that check and can fetch any existing file by name.
4. Confirm caller authority:
   - Logged-in staff with the `edit_posts` capability → allowed.
   - Anonymous → verify `token` against the ticket's `_ticket_token` meta with `hash_equals()`.
5. `realpath()` the resolved file path and the protected folder; `swh_file_is_inside()` confirms the file is below the folder (path plus directory separator, so a sibling such as `swh-helpdesk-old/` is outside) and is a file. Anything else, or a failed `realpath()` → 404.
6. Send `Cache-Control: no-store, private` and `X-Content-Type-Options: nosniff` before `Content-Type` (`swh_file_response_headers()`, 4.2.1).
7. Stream via `readfile()` with correct `Content-Type` and `Content-Disposition: attachment`.

The portal v2 thread shows the same files as download chips (4.2.3, #596). The chips apply the gate's rules exactly (see `contract-portal.md`): files of internal notes (any `_is_internal_note` value but `''` and `'0'`), of replies or tickets that retention parked (`_swh_retention_retry_after`), and URLs outside `swh-helpdesk/` are never listed, and every chip links the token proxy below.

Download URLs use plain query args, not a REST route:

```text
https://yoursite.com/?swh_file=<filename>&swh_ticket=<id>&token=<token>
```

A REST-style `/wp-json/swh/v1/file/…` endpoint is on the roadmap (see `roadmap.md`) but **not implemented today**.

---

## Retention

| Job | Setting | Default |
|---|---|---|
| Attachment retention | `swh_retention_attachments_days` | 0 (disabled) |
| Ticket retention | `swh_retention_tickets_days` | 0 (disabled) |

Both run hourly in micro-batches to avoid timeouts, and include tickets in every post status, Trash and auto-drafts too. See `contract-cron.md`.

### Attachment retention

Deletes physical files older than N days, but **keeps** the ticket and its replies, word for word. An internal note records the clean-up. It also finds tickets and replies that only have the older keys (`_ticket_attachment_url`, `_ticket_attachment_id`, `_attachment_url`) and clears each key that exists. It reads the meta from the database, after dropping the cached copy, so a stale cache cannot block the queue or add a second note.

A row that retention parked (`_swh_retention_retry_after`, set after a file could not be deleted) keeps only the files that are still on disk in its list. If that list could not be rewritten, the client token path refuses every file of the parked ticket, or listed on the parked reply, because the old list may name a freed file name that another ticket has since taken. Staff access is unchanged.

### Ticket retention

Deletes entire tickets (and their attachments, comments, and files) that have been inactive for N days. Inactive means that the ticket was not modified and got no reply or note. Notes from attachment retention do not count.

### Which files are deleted

Retention, the per-email delete, the purge, factory reset and uninstall all decide with `swh_plan_ticket_file_deletion()` (and `swh_plan_legacy_attachment_deletion()` for pre-1.0 items). Both only read. `swh_delete_ticket_file()` plans, deletes, and returns false when the file is still there afterwards. The ticket or reply always loses its reference. The file itself:

| File | Result |
|---|---|
| In `swh-helpdesk/`, used by nothing else | Deleted |
| Also listed by another ticket or reply, in any status | Kept until the last of them goes. Tickets merged before 4.2.0 share their files |
| In the Media Library (a REST reply can attach an existing item) | Kept |
| Outside `swh-helpdesk/`, and not in the Media Library (as an item, or as a size or original of an item in the same folder) | Deleted. Versions before 1.8 uploaded to the normal `YYYY/MM/` folders without adding an item |
| Media Library item in `_ticket_attachment_id` (before 1.0) | Deleted with its item, unless it is attached to another post or another ticket or reply uses its file. The check does not see another pre-1.0 ticket that points at the same item |
| Outside the uploads folder | Never touched |

The same rules apply when a ticket is deleted for good outside the plugin's tools: *Delete permanently*, *Empty trash* and `wp post delete --force` (any permanent `wp_delete_post()` of a ticket; custom post types are never sent to the trash by it). See "Delete permanently and Empty trash" below.

`swh_delete_ticket_and_files()` plans every file and pre-1.0 item of the ticket and its replies before it deletes any. If a check fails with a database error, the tool stops and nothing of that ticket has been deleted. When a file cannot be deleted, the ticket is still deleted, the ticket ID (never the file name) is written to the PHP error log, and the function returns false; the settings page shows "Some files may remain". If `wp_delete_post()` does not return the post, the function throws. If `wp_delete_post()` fails after the files were deleted, the ticket stays listed with references to files that are gone; a retry finishes it. The cron jobs that delete only files keep the reference of a file that stayed and park the row for a day (see `contract-cron.md`).

### Delete permanently and Empty trash

*Since 4.2.3.* `swh_delete_files_before_ticket_delete()` runs on `before_delete_post` at priority 9 and deletes the files of a `helpdesk_ticket` post through `swh_delete_ticket_files()`, the first half of `swh_delete_ticket_and_files()`. Core runs the hook before it removes the post, its comments and its meta, so the attachment lists of the ticket and of every reply (internal notes too) can still be read. Only the helpers above delete: `swh_resolve_upload_url()`, `swh_is_ticket_file_in_use()` and the Media Library check. A file another ticket or reply lists stays; the ticket being deleted and its own replies do not count as users. Trashing runs `wp_trash_post`, never `before_delete_post`, so a trashed or restored ticket keeps its files.

- `swh_delete_ticket_and_files()` stays the entry for Tools and cron. It deletes the files first, then marks the ticket (`swh_ticket_delete_in_progress()`, per ticket ID, cleared in `finally`) so that its own `wp_delete_post()` does not run the hook again. A failure cannot leave the mark set for the rest of the request.
- A database error in the hook (`RuntimeException`) is logged with the ticket ID only and core's delete goes on. Nothing of that ticket has been deleted by then, so its files stay on disk for a manual clean-up.
- A file that cannot be deleted is logged with the ticket ID only, and core's delete goes on.

Stored URLs are matched by the path after the uploads folder, so files are still found after the site moves to `https`, another domain or a subfolder.

An attachment list that cannot be read (for example after a plain search and replace in the database) is logged with the ticket number only. The settings page then warns that files may remain, and attachment retention says so in its internal note. Such a list on another ticket still protects the files it names.

**Site Health (4.2.3).** The log line alone is easy to miss, so the ticket is also recorded in the option `swh_damaged_attachment_lists` (see `data-dictionary.md`). `swh_record_damaged_attachment_list()` is called from the two attachment-retention branches and from `swh_delete_ticket_files()`, which covers Delete permanently, Empty trash and `wp post delete`; the delete path records `deleted: true`. It is never called from a read path, because `swh_query_file_urls()` also runs on every download. The Site Health test "Helpdesk attachment lists" (`admin/class-site-health.php`) shows the tickets with their edit links and says to check the `uploads/swh-helpdesk` folder. An entry drops when the ticket's lists read fine again, and expires after 90 days when the ticket was deleted or retention already removed the damaged list; a list that is still damaged stays. Uninstall stays log-only: no code remains afterwards to show anything, and the option is deleted with the other settings.

---

## Where files are looked up

*Since 4.2.3.* After the uploads folder was renamed or moved, or a site became multisite, older files can still sit in another uploads folder. `swh_file_search_dirs()` lists the folders, once per request: (1) the current `wp_get_upload_dir()['basedir']`; (2) on multisite, `wp-content/blogs.dir/<blog id>/files`; (3) `wp-content/uploads`, except on a subsite (a subsite never searches another site's folder, for reading or deleting, because the access check only knows this site's tickets and a bare name could otherwise reach the main site's file); (4) anything added through the `swh_file_search_dirs` filter. Folders that do not exist and duplicates (by `realpath()`) are dropped.

`swh_locate_plugin_file( $name )` decides where an already authorised name lives. It runs after the access decision (`swh_ticket_has_file()` by name, token, expiry, internal-note and parked rules), which is unchanged.

1. The name must be a bare file name: no path separator, no `..`, no NUL, and `basename()` leaves it unchanged. Anything else is refused before the filesystem is touched.
2. Folders are tried in list order. A later folder is consulted only when the path does not exist in the earlier ones. A path that exists but resolves outside its `swh-helpdesk/` folder (a link out of the tree) is refused and the search stops.
3. The `realpath()` of the file must be inside the `realpath()` of that folder's `swh-helpdesk/` (`swh_file_is_inside()`).

The same list is used by the file fingerprint, by `swh_resolve_upload_url()` (so retention, permanent delete and the REST reply delete find a file in a fallback folder) and by the uninstall clean-up of the folder guard files. Fallback folders are searched only for the plugin's own files, which are exactly `swh-helpdesk/<bare name>`; a stored URL with a `..` segment, a backslash or a NUL is refused before any filesystem call, and a Media Library file is looked for in the current uploads folder alone. Uninstall skips a folder whose `swh-helpdesk` is a link.

---

## Path safety

The single most-attacked surface in any file-serving plugin. Hard rules:

1. **Every delete path is validated with `realpath()`.** It must be in the protected directory, or be an old upload as described in "Which files are deleted".
2. **Every read path is validated with `realpath()` against the protected directory.**
3. **No user-supplied path is ever passed to PHP filesystem functions.** Inputs are attachment IDs; paths are derived from `get_attached_file()`.
4. **Filenames in `Content-Disposition` are sanitized** to strip path separators.
5. **The protected directory `.htaccess` is regenerated on activation** in case an operator deletes it.

---

## Invariants

1. **MIME + extension are both checked** before storage.
2. **All serving goes through `swh_serve_file()`**; no direct `wp-content/uploads/swh-helpdesk/` URLs are valid.
3. **Anonymous access requires a valid portal token** (constant-time compared).
4. **Staff access requires `edit_posts` on the parent ticket** — not just `read_post`.
5. **A token opens only that ticket's files** (4.2.0, `swh_resolve_file_request()`): files in its own list, in the list of a reply a client can see (approved or pending, not trashed, spam or internal notes — the portal thread's rule), or moved by a merge into a ticket in an intact chain (grant in `_swh_merged_files`). Anything damaged or unreadable is refused.
   The name offered in `Content-Disposition` is found after that decision and never changes it: `swh_original_file_name()` reads the maps of the ticket, and, for a file the source holds a `_swh_merged_files` grant for, those of the tickets it was merged into (the chain, at most 25), so a merged source's old link keeps the original name (4.2.3). Internal-note labels are skipped for a client on the target too. Names are written with `wp_slash()` because meta writes unslash, so a backslash in a name survives.
5. **Files of tickets and replies are deleted only through `swh_delete_ticket_file()`.** `swh_delete_file_by_url()` is only for a file that the same request uploaded.
6. **Retention runs in micro-batches** (no whole-table scans inside a single cron tick).

## REST reply attachments (Phase 4, #363)

`POST /swh/v1/tickets/{id}/replies` accepts `attachments` as an `int[]` of media IDs (NOT a multipart `$_FILES` upload — clients pre-upload through the media library or `/wp-json/wp/v2/media`, then reference the resulting IDs). The reply-insert helper (`swh_insert_helpdesk_reply()`, invariant #20) validates each ID against `swh_allowed_upload_mimes()` — image/jpeg, image/gif, image/png, application/pdf, application/msword, application/vnd.openxmlformats-officedocument.wordprocessingml.document, text/plain. An ID that does not exist, is not an `attachment` post type, or whose MIME falls outside the allowlist rejects the whole POST with `swh_rest_validation_failed` and `data.errors.attachments` populated.

**Downloading (v4.2.1, #583).** The `url` of each item in a reply's `attachments` (REST and the `ticket.replied` webhook body) is `GET /swh/v1/tickets/{id}/replies/{reply_id}/attachments/{index}`, which sends the file as an attachment after the same checks as reading the reply (see `security-model.md`). A webhook receiver needs an API key with `read` scope. Only files in `swh-helpdesk/` are served, and only they get the route URL. A Media Library item (the kind a REST reply attaches, stored under `uploads/YYYY/MM/`) keeps its own public address in `url`. The schema chooses by the stored relative path (`swh_upload_url_to_relative_path()` starts with `swh-helpdesk/`), not by the file on disk, so a protected file that is missing still gets the route URL, and the route answers `404` for it; the raw address of the protected folder is never given out.

The admin save-post path still owns the `$_FILES` pipeline; the helper accepts `attachment_urls` (pre-uploaded URLs from `swh_handle_multiple_uploads()`) as an alternative input shape, so the two paths share the same comment-meta writer without duplicating the upload pipeline.

---

## Failure modes

| Scenario | Behavior |
|---|---|
| Disallowed extension | Upload rejected; rest of submission proceeds. In the portal the client is told the allowed types |
| File over size limit, or too many files | Upload rejected; rest of submission proceeds. In the portal the client is told which limit applied |
| Every file refused and no text (portal reply) | Nothing saved; the client gets an error |
| MIME mismatch (extension says PNG, content is something else) | `wp_handle_upload` rejects; upload fails |
| Anonymous request without token | 403 |
| Token mismatch | 403 |
| Attachment ID points outside the protected dir | 403 (realpath check) |
| `wp_handle_upload` filesystem failure | Submission proceeds without the file; surfaces in JS as upload error |
| Inbound email file refused | The reply is saved and ends with a note naming the file and the reason (`contract-inbound-webhook.md`) |

---

## What integrators may rely on

- The `swh_allowed_file_types` filter signature.
- The protected directory path.
- The token-gated serving URL structure for v4.x.

## What integrators may NOT rely on

- The exact `_ticket_attachments` storage shape (URL list today; might change).
- Internal helper names not exposed in `docs/hooks.md`.

---

## Routing

| Touching … | Read also |
|---|---|
| MIME / extension list | This doc + `security-model.md` |
| Serving / proxy | This doc + `security-model.md` + `contract-portal.md` |
| Retention | This doc + `release_v4.x.x_roadmap.md` |
| Storage location | `data-dictionary.md` + `security-model.md` |
| Frontend upload UI | `design-guide.md` + `accessibility.md` (progress region) |
