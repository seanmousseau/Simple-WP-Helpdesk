# Extended Test Plan — Release-Candidate Sign-Off Runbook

**Audience:** the person preparing a `dev → main` release-candidate PR.
**When to run:** **once per RC**, after all per-push CI gates are green.
**Where:** against the dev WordPress instance (URL in `$WP_TESTING_URL`).
**Expected duration:** 60–90 minutes.
**Output:** sign-off block at the bottom of this document, copy-pasted into the RC PR description.

## What this is and isn't

This is the **slow, human-paced sanity check** that runs once before promoting a feature branch to `main`. It exercises the surfaces that the Docker-based per-push CI cannot meaningfully cover:

- The real inbound-email webhook (SMTP→WP path, IMAP visibility, real MTA-induced timing)
- Real-WP deliverability through the actual SMTP queue
- Real role hierarchy (3 technician accounts) interacting under capability restrictions
- Visual and accessibility judgment on real markup at real screen sizes
- Multi-step operator flows (Cmd+K → drawer edit → email sent → client receives → client clicks portal link → CSAT → reports update)

**This is NOT a replacement for the per-push gates.** All of these stay in place:
`make test-docker`, `make e2e-docker`, PHPUnit suite (234 tests / 448 assertions today), `bin/matrix-lint.php`, invariant tests, REST envelope contract tests, PHPCS, PHPStan L9, Semgrep.

## How to use this document

1. Open a real RC PR titled `release/vX.Y.Z` (target branch `main`).
2. Set the wp-cli bridge env vars. The scripts load the rest themselves through `testing/scripts/env_loader.py` (real environment > `testing/.env` > `.env` > `~/.claude/dev-secrets.env`, with OpenBao field names aliased); run them under the wrapper:
   ```bash
   export SSH_TARGET=<user@host> WP_CONTAINER=<container> WP_PATH=<path>
   ~/bin/bao-env secret/dev/wordpress-testing -- ~/bin/bao-env secret/dev/mail -- <command>
   ```
3. **Run Section 0 first — `python3 testing/extended/verify_env.py`**. This catches dev-secrets.env issues (missing vars, password mangling, IMAP/SMTP login failures) before they derail later sections. Don't proceed until this is green.
4. Run pre-flight cleanup: `make test-extended-cleanup CONFIRM=1` (deletes any leftover `CLAUDE-TEST-*` tickets and stale test-mailbox messages).
5. Work through each numbered section below. Each step has three parts:
   - **Do** — the action to perform (with the exact command or click path).
   - **Expect** — what should happen.
   - **Verify** — how to confirm; often a CLI command whose output you paste into the PR.
6. As you go, tick the checkbox at the end of each section.
7. At the bottom, fill in the **Sign-off block** and paste it into the PR description.

Any failure during the runbook blocks the RC. File an issue with the section number and the actual-vs-expected output, then fix and re-run **only the failed section** (unless the fix touches other surfaces).

## Environment

| Resource | Where | Credentials |
|---|---|---|
| WordPress test instance | `$WP_TESTING_URL` | `$WP_TESTING_USER` / `$WP_TESTING_PASS` |
| Technician #1 | same | `$WP_TESTING_TECH_USER_1` / `$WP_TESTING_TECH_PASS_1` |
| Technician #2 | same | `$WP_TESTING_TECH_USER_2` / `$WP_TESTING_TECH_PASS_2` |
| Technician #3 | same | `$WP_TESTING_TECH_USER_3` / `$WP_TESTING_TECH_PASS_3` |
| Test mailbox (IMAP) | `$MAIL_IMAP_ADDRESS:$MAIL_IMAP_PORT` | `$MAIL_USERNAME` / `$MAIL_PASSWORD` |
| Test mailbox (SMTP) | `$MAIL_SMTP_ADDRESS:$MAIL_SMTP_PORT` | same |
| Webmail (visual confirmation) | `$MAIL_WEB` | same |
| Webhook inbound addresses | comma-separated list in `$WP_WEBHOOK_TIED_TO` | (no auth — wired to the plugin's inbound endpoint) |
| WP-CLI bridge (read/write) | `ssh $SSH_TARGET → docker exec $WP_CONTAINER → wp --path=$WP_PATH` | SSH key from the operator's machine. For a host that accepts only short-lived certificates, set `SSH_KEY_FILE` to the key; its `-cert.pub` file is read for every connection. Keep it fresh as `testing/extended/README.md` describes. |

**Env file gotcha:** values containing `$` must be **single-quoted** in `dev-secrets.env`. Double quotes trigger shell variable expansion when the file is sourced — `$1xyz` becomes empty (or whatever `$1` is set to), silently mangling passwords. The verifier in section 0 cross-checks runtime length against the literal value-length in the file and will flag any mismatch.

All test tickets created by this runbook must use the prefix **`CLAUDE-TEST-`** in the title so the cleanup script can find them later. Scripts auto-append a UTC timestamp (`CLAUDE-TEST-WEBHOOK-YYYYMMDD-HHMMSS-<random>`) so two operators running concurrently don't collide and stale runs are visually distinguishable.

---

## Section 0 — Environment verification (≈1 min — **scripted**)

Always run this BEFORE any other section. Catches dev-secrets.env issues
that have historically derailed runbook starts (missing vars, password
mangled by shell expansion, IMAP/SMTP not reachable).

- **Do:**
  ```bash
  export SSH_TARGET=root@... WP_CONTAINER=... WP_PATH=...
  ~/bin/bao-env secret/dev/wordpress-testing -- ~/bin/bao-env secret/dev/mail -- \
    python3 testing/extended/verify_env.py
  ```
- **Expect:** `PASS — environment is ready for the runbook.` and a list of
  green ticks for each required check.
- **Verify:** Exit code 0. If anything is red, fix the dev-secrets file
  (typically: switch a double-quoted password to single quotes) and
  re-source before continuing.

- [ ] Section 0 complete.

---

## Section 1 — Authentication and access control (≈8 min)

### 1.1 — Admin login

- **Do:** Open `$WP_TESTING_URL/wp-login.php` and log in with `$WP_TESTING_USER` / `$WP_TESTING_PASS`.
- **Expect:** Land on the WP admin dashboard. No PHP notices in the page source. The helpdesk menu (labelled `Tickets`) appears in the left sidebar.
- **Verify:** View source, search for `xdebug` / `Notice:` / `Warning:` / `Fatal` — none should be present.

### 1.2 — Technician role exists with documented caps

- **Do:** Open `$WP_TESTING_URL/wp-admin/users.php?role=technician`.
- **Expect:** All three technician users (`$WP_TESTING_TECH_USER_1`, `$WP_TESTING_TECH_USER_2`, `$WP_TESTING_TECH_USER_3`) listed.
- **Verify:** Each row shows role `Technician` (not `Administrator`, not `Subscriber`).

### 1.3 — Subscriber blocked from helpdesk admin

- **Do:** Open a private window. Log in as any subscriber-level user (or create one with WP-CLI: `wp user create test-sub test-sub@example.com --role=subscriber --user_pass=x`). Navigate to `$WP_TESTING_URL/wp-admin/edit.php?post_type=helpdesk_ticket`.
- **Expect:** "Sorry, you are not allowed to access this page." OR redirect to dashboard with no Helpdesk menu visible.
- **Verify:** No ticket list rendered. No `swh-inbox-*` markup.

### 1.4 — Restrict-to-assigned permission gate

- **Do:** As admin, enable `Settings → Routing → Restrict technicians to assigned tickets`, and note then clear `Settings → Routing → Default Assignee` (otherwise new tickets are assigned and #3 is not unassigned). Create three `CLAUDE-TEST-RTA-{1,2,3}` tickets via the public form. Assign #1 to tech1, #2 to tech2, leave #3 unassigned. In a private window, log in as tech1 and open the inbox.
- **Expect:** tech1 sees ONLY ticket #1. Tickets #2 and #3 are absent.
- **Verify:** Manually attempt to open ticket #2's edit URL (`/wp-admin/post.php?post=NNN&action=edit`) directly. Expect HTTP 403 — "You are not assigned to this ticket."
- **Cleanup at end:** disable the setting again and restore the default assignee, so other sections work normally.

- [ ] Section 1 complete.

---

## Section 2 — Inbound-email webhook (≈10 min — **scripted**)

This is the most-critical-and-most-likely-to-break surface. We have a dedicated script.

### 2.1 — Pre-flight: secret is configured

- **Do:** Confirm `Settings → Integrations → Inbound Webhook Secret` is populated. Note its value (mask in any pasted output).
- **Expect:** Non-empty value.
- **Verify:** `wp option get swh_settings_integrations --format=json | jq '.inbound_secret | length'` — should be > 20.

### 2.2 — Round-trip: real SMTP send → WP comment

- **Do:** Run `python3 testing/extended/webhook_roundtrip.py`. The script:
  1. Creates a ticket via WP REST tagged `CLAUDE-TEST-WEBHOOK-<timestamp>`.
  2. Extracts the ticket's `_ticket_uid` (`TKT-NNNN`).
  3. SMTP-sends an email FROM `$MAIL_USERNAME` TO the first address in `$WP_WEBHOOK_TIED_TO` with `Re: [TKT-NNNN] roundtrip` in the subject.
  4. Polls WP REST every 2 seconds (max 60 seconds) for a new helpdesk_reply comment on the ticket.
  5. Reports `PASS` or `FAIL` with the comment ID and body, or a diagnostic if it timed out.
- **Expect:** `PASS` with comment ID > 0 and body containing "roundtrip".
- **Verify:** Paste the script's full output into the PR.

### 2.3 — Round-trip: second inbound address

- **Do:** Same as 2.2 but with `--inbound-address <second entry from $WP_WEBHOOK_TIED_TO>`. (Inspect the env var, pick the second comma-separated address.)
- **Expect:** `PASS`. Every inbound address listed in `$WP_WEBHOOK_TIED_TO` must route to the same webhook.
- **Verify:** Paste output.

### 2.4 — Sender mismatch is rejected

Steps 2.4–2.6 need the [reference adapter](../examples/inbound-email/README.md) on the mail server (as in 2.8). The script shows only that no reply appeared. The adapter log (`SWH_WEBHOOK_LOG`) shows why: the plugin itself logs nothing for these rejections.

- **Do:** `python3 testing/extended/webhook_roundtrip.py --expect-rejection sender_mismatch`. The script auto-uses `$WP_TESTING_CLIENT_EMAIL_2` as the sender (a different authorized alias from the same SMTP account, since the relay rejects MAIL FROM addresses it doesn't own).
- **Expect:** `PASS — webhook correctly rejected sender_mismatch`.
- **Verify:** The adapter log line written at the time of this run is `swh-inbound: HTTP 200 {"success":false,"error":"sender_mismatch"}`. A different `error`, or no line, fails the step. Paste the script output and the log line.

> **SMTP relay constraint (#444):** The `--sender-override` option cannot use an arbitrary external address (e.g. `nobody@example.invalid`). Credentialed SMTP relays — including cowmail.ca and most providers — reject such addresses at the MAIL FROM stage with `5.7.1 Sender address rejected: not owned by user`, so the script can't even deliver the message to test WP's rejection path. Use a different alias of the **same authenticated account** (e.g. `$WP_TESTING_CLIENT_EMAIL_2`) so the relay accepts the envelope and WP's `hash_equals` check on `_ticket_email` becomes the rejection point.

### 2.5 — No `[TKT-XXXX]` in subject is rejected

- **Do:** `python3 testing/extended/webhook_roundtrip.py --expect-rejection no_ticket_id`. The script builds its own subject without a `[TKT-` tag (`Plain subject, no tag <marker>`), as `ticket_not_found` builds a `[TKT-999999]` one. `--subject-override` is still accepted if you want a particular subject.
- **Expect:** `PASS — webhook correctly rejected no_ticket_id (no comment appeared within 60s).`
- **Verify:** The adapter log line written at the time of this run is `swh-inbound: HTTP 200 {"success":false,"error":"no_ticket_id"}`. A different `error`, or no line, fails the step. Paste the script output and the log line.

### 2.6 — Subject references a non-existent ticket UID

- **Do:** `python3 testing/extended/webhook_roundtrip.py --expect-rejection ticket_not_found`. The script crafts a subject like `Re: [TKT-999999] …` referencing a UID that doesn't exist.
- **Expect:** `PASS — webhook correctly rejected ticket_not_found`.
- **Verify:** The adapter log line written at the time of this run is `swh-inbound: HTTP 200 {"success":false,"error":"ticket_not_found"}`. A different `error`, or no line, fails the step. Paste the script output and the log line.

### 2.7 — Auth-layer rejections (bypassing SMTP)

SMTP can't exercise the bearer-auth code paths because by the time SMTP completes, the message is already inbound. These tests POST directly to the webhook with wrong/missing auth:

- **Do:**
  ```bash
  # Wrong bearer token
  python3 testing/extended/webhook_direct_post.py --post-id <any-real-ticket-id> \
      --bearer "wrong-secret" --expect-status 401
  # Missing Authorization header
  python3 testing/extended/webhook_direct_post.py --post-id <any-real-ticket-id> \
      --no-auth-header --expect-status 401
  ```
- **Expect:** Both return `PASS` with HTTP 401 and `code: "swh_unauthorized"`.
- **Verify:** Paste output.

### 2.8 — Real mail round trip with an attachment (4.3.0)

Needs the [reference adapter](../examples/inbound-email/README.md) installed on the mail server (mailcow: Dovecot Sieve). `webhook_roundtrip.py` sends text only, so this step is by hand.

- **Do:** On a `CLAUDE-TEST-` ticket, reply from the ticket's client mailbox to an address in `$WP_WEBHOOK_TIED_TO`, keeping `[TKT-NNNN]` in the subject. Attach a small PNG and a PDF.
- **Expect:** One new reply with both files as download links in the admin editor and in the portal. Both download and open. The adapter log shows `"attachments_saved":2,"attachments_refused":0`. A signature logo, if your mail client adds one, is saved as a third file.
- **Verify:** Paste the adapter log line.

### 2.9 — A post larger than `post_max_size` (4.3.0)

- **Do:** Read **Tools → Site Health → Info → Server → PHP post max size**. Make a file larger than that (here for 8M) and post it:
  ```bash
  head -c 9000000 /dev/urandom > /tmp/CLAUDE-TEST-big.bin
  python3 testing/extended/webhook_direct_post.py --post-id <any-real-ticket-id> \
      --attach /tmp/CLAUDE-TEST-big.bin --expect-status 413 --expect-error payload_too_large
  ```
- **Before:** PHP `display_errors` must be off (Site Health → Info → Server, or `php -i`). With it on, PHP answers 200 with its own warning before the plugin runs, and the step cannot pass (see `contract-inbound-webhook.md`). `memory_limit` must be at least 5 × `post_max_size`, as `docs/inbound-webhook.md` requires: WordPress reads and decodes the whole body before the plugin's check runs, so with less memory the post ends in a 500 (memory exhausted) instead of the 413.
- **Expect:** `PASS`, and one line in the PHP error log that names `post_max_size`. No reply is added. If the web server's own body limit is lower, it answers 413 itself with no JSON body; note that in the PR.
- **Verify:** Paste output.

### 2.10 — Postmark-shaped post (4.3.0)

- **Do:** Post Postmark's field names, with the secret and the ticket's client address in the environment (`SWH_INBOUND_SECRET`, `CLIENT`), so neither is on a command line:
  ```bash
  TICKET_UID=TKT-NNNN python3 - <<'PY'
  import base64, os, requests
  r = requests.post(os.environ["WP_TESTING_URL"].rstrip("/") + "/wp-json/swh/v1/inbound-email",
      headers={"Authorization": "Bearer " + os.environ["SWH_INBOUND_SECRET"]},
      json={"From": os.environ["CLIENT"], "Subject": "CLAUDE-TEST-postmark [%s]" % os.environ["TICKET_UID"],
            "TextBody": "CLAUDE-TEST Postmark-shaped reply",
            "Attachments": [{"Name": "CLAUDE-TEST-note.txt", "ContentType": "text/plain",
                             "Content": base64.b64encode(b"CLAUDE-TEST").decode()}]},
      timeout=60)
  print(r.status_code, r.text)
  PY
  ```
- **Expect:** `200 {"success":true,"attachments_saved":1,"attachments_refused":0}`; the reply and its file show on the ticket.
- **Verify:** Paste output.

- [ ] Section 2 complete.

---

## Section 3 — Outbound email deliverability (≈8 min — **scripted**)

### 3.1 — Admin reply lands in client mailbox

- **Do:**
  1. Create `CLAUDE-TEST-OUT-1` ticket as client (use `$WP_TESTING_CLIENT_EMAIL_1` as the requester address). Capture the `_ticket_uid`.
  2. As admin, open the ticket in the drawer and post a reply containing the marker string `OUTBOUND-DELIVERY-CHECK-<timestamp>`.
  3. Run `python3 testing/extended/email_delivery_check.py --to "$WP_TESTING_CLIENT_EMAIL_1" --subject-contains "TKT-" --body-contains "OUTBOUND-DELIVERY-CHECK-<timestamp>" --timeout 60`.
- **Expect:** `PASS` — message arrived in the client address's mailbox within 60s with the expected ticket UID in the subject and marker in the body.
- **Verify:** Paste output.

### 3.2 — Mark-resolved email differs from generic reply email

- **Do:** Continuing from 3.1's ticket: post a second reply with the "Mark resolved" checkbox checked, marker `RESOLVED-CHECK-<timestamp>`. Wait, then check the inbox again.
- **Expect:** Email subject reflects the `em_user_resolved` template (typically contains "resolved"), not the plain reply template. Body contains the marker.
- **Verify:** `python3 testing/extended/email_delivery_check.py --to "$WP_TESTING_CLIENT_EMAIL_1" --subject-contains "resolved" --body-contains "RESOLVED-CHECK-<timestamp>" --timeout 60` returns `PASS`.

### 3.3 — Assignment email fires for the new assignee

- **Do:** Create `CLAUDE-TEST-OUT-3` ticket. In the drawer, set the assignee to tech1.
- **Expect:** Tech #1's email address (`$WP_TESTING_TECH_EMAIL_1`) receives an "assigned" email within 60s.
- **Verify:** `python3 testing/extended/email_delivery_check.py --to "$WP_TESTING_TECH_EMAIL_1" --subject-contains "assigned" --timeout 60`.

- [ ] Section 3 complete.

---

## Section 4 — Portal flow (client-facing) (≈10 min)

### 4.1 — Token link opens portal

- **Do:** From the email received in 3.1, click the "View ticket" link (in a private browser window — must work unauthenticated).
- **Expect:** Portal v2 page loads. Shows the ticket subject, status, and the full reply thread (including the admin reply from 3.1, no internal notes).
- **Verify:** Inspect the URL — must contain `swh_ticket=` and `token=` query params. Page title is the ticket subject.

### 4.2 — Client reply via portal

- **Do:** In the portal, post a reply with marker `PORTAL-REPLY-<timestamp>`.
- **Expect:** Reply appears in the thread immediately (no full page reload, or reload completes within 2s). Status shown remains the same (or moves to "Open" if it was "Pending").
- **Verify:** Admin inbox shows the ticket with the new client reply highlighted as unread. The reply marker is visible in the activity log.
- **Verify (4.2.3):** Attach a file to the reply: it shows as a download chip under the new bubble at once and after a reload; clicking it opens the file in a new tab (served `inline`), under its original name. A file on an internal note never shows a chip.

### 4.3 — Client close → reopen does not get rate-limited

- **Do:** From the portal, click "Close ticket" (or equivalent). Immediately click "Reopen ticket".
- **Expect:** Both actions succeed, each one as soon as the page answers (mail is sent during the request, so each can take several seconds). **No "please wait" / rate-limit error.** (If you see one, gap #9 has regressed — file a P0.)
- **Verify:** Ticket status returns to Open in the admin inbox.

### 4.4 — CSAT prompt after close

- **Do:** From the portal, close the ticket. The page should display a 1–5 satisfaction prompt.
- **Expect:** Prompt is visible, keyboard-focusable. Submit a rating of 4.
- **Verify:** In Reports, with a range that covers the ticket's created date, the Satisfaction (CSAT) tile shows the average rating and the number of ratings (one rated ticket: `4.0`, 1 rating). A second rated ticket updates both. A second rating on the same closed ticket is refused. Reload the portal link: the rating shows as `Your rating: 4 of 5` and no widget. Reopen the ticket: the tile drops the rating until the ticket is closed and rated again, and the widget is back after the next close.

### 4.4a — CSAT can be disabled (v4.0.3 #471)

- **Do:** As admin, go to Settings → Portal → uncheck "Show CSAT widget". Save. Reload the page; verify the checkbox is unchecked. As a client, close a fresh ticket via the portal.
- **Expect:** No 1–5 star widget renders. Only the close-success message appears.
- **Verify:** View page source — search for `swh-csat`. Must yield zero matches.
- **Restore:** Re-enable the toggle so subsequent runs/tests keep the default behaviour.

### 4.4b — Custom CSAT prompt text persists (v4.0.3 #471)

- **Do:** At Settings → Portal, change the "Prompt text" field to a unique marker like `RC-CSAT-PROMPT-<timestamp>`. Save. Close a fresh ticket as a client.
- **Expect:** The widget heading shows the custom marker exactly.
- **Restore:** Reset to default via the "Reset to default" link on the field.

### 4.5 — Internal note is NOT visible in portal

- **Do:** As admin, add an internal note containing the marker `INTERNAL-LEAK-CHECK-<timestamp>`. Refresh the portal page in the client's window.
- **Expect:** Internal note is **absent** from the client's portal view. The reply thread does not contain the marker.
- **Verify:** View page source in the portal window. Search for the marker — must yield zero matches.

- [ ] Section 4 complete.

---

## Section 5 — Admin inbox surfaces (≈10 min)

### 5.1 — Default view per role

- **Do:** As admin, navigate to the inbox. As tech1 in a private window, do the same.
- **Expect:** Both default to the documented "All" view (NOT "Unassigned" — that v4.0.0 default regression must not return).
- **Verify:** Read the active view label at the top of the left rail.

### 5.2 — Filters apply client-side ("My Open")

The status chips in the inbox are read-only labels, so use a saved view.

- **Do:** Assign two `CLAUDE-TEST-` tickets to yourself, one with status **Open** and one with status **In Progress**. Leave an **Open** ticket assigned to someone else. Click **My Open** in the left rail.
- **Expect:** **My Open** becomes the active view and the page does not reload. Both tickets assigned to you, **Open** and **In Progress**, are listed (#678); the other person's ticket is not. A **Resolved** or **Closed** ticket assigned to you is not listed.
- **Verify:** Note the active view label and that My Open lists both statuses. Reload the page: the view goes back to **All**, as in 5.1 (see #504).

### 5.3 — Saved views (read-only in 4.2.x)

- **Do:** Open the views list in the left rail (headed `Saved views`). Select a built-in view, then each shared view that has been set up, if any. Shared views come only from REST, so a fresh site has none.
- **Expect:** The built-in views and any shared (admin-defined) views are listed, and selecting one filters the list.
- **Verify:** The list matches the selected view. The `+ Add view` button is hidden in 4.2.x: creating a view has no inbox UI yet (the REST routes exist), and there is no Settings screen for shared views. A personal view made through REST shows under `My views` with a `⋯` menu to rename or delete it. Mark creating a view as N/A in the sign-off.

### 5.4 — Bulk actions

- **Do:** Select 2 tickets via row checkboxes. Bulk bar should appear at the bottom. Click "Close".
- **Expect:** Both tickets transition to Closed. Bulk bar disappears. Inbox refreshes to reflect new statuses.
- **Verify:** Confirm via `wp post meta get <id> _ticket_status` for both.

### 5.5 — Cmd+K palette

- **Do:** Press `Cmd+K` (or `Ctrl+K` on Linux). Type a ticket UID's numeric suffix (e.g. `42`).
- **Expect:** Palette suggests matching tickets within 200ms. Hitting Enter opens that ticket's drawer.
- **Verify:** Drawer opens with correct ticket subject.
- **Keyboard (v4.2.3):** With no mouse, type `high` and press `Enter`: the palette closes and the High priority view is active. Reopen, type a ticket subject, press `ArrowDown` / `ArrowUp` (selection moves and wraps, outline visible), then `Enter` to open the drawer. `Tab` from the input must not land on a result.
- **Drawer keyboard (v4.2.3):** Open a ticket drawer from a row with `Enter`. Focus must be inside the drawer; `Tab` and `Shift+Tab` cycle inside it and never reach the page behind. `Esc` (or the x button) closes it and the row has focus again. Open a ticket from the palette: `Esc` lands on that ticket's row. With the palette open over the drawer, `Esc` closes only the palette.

### 5.6 — Drawer field edits + optimistic version

- **Do:** In the drawer, change the priority and the status. Save.
- **Expect:** Both changes persist on reload. No 409 conflict (you are the only editor).
- **Verify:** Refresh, confirm new values.

- [ ] Section 5 complete.

---

## Section 6 — Settings (≈10 min)

For each settings tab (General, Assignment & Routing, Portal, Email Templates, Messages, Anti-Spam, Integrations, Canned Responses, Templates, Tools):

### 6.x.1 — Tab loads without PHP notices

- **Do:** Navigate to the tab.
- **Expect:** Page renders. No PHP notices/warnings in page source.

### 6.x.2 — One field saves and persists across reload

- **Do:** Change a single field on the tab (e.g. on General, edit "Default priority"; on Email, edit "Email Header Logo URL"; on Portal, edit "Thank-you message"; on Integrations, edit "Webhook secret"). Save.
- **Expect:** Toast/admin notice confirms save. Reload the page.
- **Verify:** Field value persists.

Tick each tab below:

- [ ] General
- [ ] Assignment & Routing
- [ ] Portal (v4.0.3)
- [ ] Email Templates
- [ ] Messages
- [ ] Anti-Spam
- [ ] Integrations (v4.0.3)
- [ ] Canned Responses
- [ ] Templates
- [ ] Tools

### 6.x.3 — Reply-by-Email webhook (v4.0.3 relocation)

- **Do:** Confirm the Reply-by-Email webhook URL + secret fields are on the **Integrations** tab (moved from Email Templates in v4.0.3).
- **Expect:** Both fields visible under "Reply-by-Email Webhook" fieldset. The webhook URL is non-editable code text. The secret is a `type=password` field with autocomplete off.
- **Verify:** The Email Templates tab no longer shows the webhook URL or secret.

### 6.8 — `wp option get swh_settings_<group>` reflects writes

- **Do:** Pick one tab you just edited. Run `wp option get swh_settings_<group> --format=json`.
- **Expect:** The changed key shows the new value.

### 6.9 — Grouped + flat mirror consistency (v4.0.0 + v4.0.3)

- **Do:** Edit a setting in any non-General tab via the UI (e.g. Portal → "Skip link label" to a unique marker). Save.
- **Expect:** Both `wp option get swh_settings_<group>` AND `wp option get swh_<key>` return the new value — `swh_set_option()` mirrors writes to the legacy flat option for back-compat. Reads in `swh_get_string_option()` rely on this mirror.
- **Why this matters:** If the mirror is broken, runtime reads (e.g., the inbound webhook auth) would silently use stale data even though the UI shows the new value.

### 6.10 — Send Test Email picker (4.2.3)

- **Do:** In Settings > Email Templates, pick each of the 16 templates in turn in the Send Test Email picker and send it to your own address.
- **Expect:** 16 sample emails arrive, each with the subject and body of the chosen template.

- [ ] Section 6 complete.

---

## Section 7 — Reports + dark mode (≈10 min — visual)

### 7.1 — Reports KPIs render against real ticket history

- **Do:** Navigate to Reports.
- **Expect:** All KPI tiles render with numeric values (not "—" or "Loading…" stuck). Charts paint within 3 seconds.
- **Verify:** Eye check + screenshot for the sign-off block.

### 7.2 — Range selector reactively filters

- **Do:** Click `7d`, then `30d`, then `90d`. Observe KPI tiles.
- **Expect:** Tile values change between ranges (unless the test data is genuinely identical). Active button is visually distinct.
- **Verify:** Eye check.

### 7.3 — Change chips show direction

- **Do:** Open Reports on a site with tickets in both the range and the range before it. Pick `30d`, then `90d`.
- **Expect:** The four report cards each show a change chip with an arrow, a percentage and green or red; lower resolution time, first-response time and open backlog are green. Total and weekly volume stay grey.
- **Verify:** Each chip has hidden text ("better", "worse" or "no change") that a screen reader reads. The status chip starts with "Open", the weekly chip with "Opened".

### 7.4 — Dark mode visual sanity (**partly scripted**)

- **Do:** Run `python3 testing/extended/capture_screenshots.py` (add `--self-check` to also assert the DOM hooks). The script signs in once, uses the host the login lands on for every request, and switches themes through the real controls on **Settings → Portal → Theme** (`swh_admin_theme` and `swh_portal_theme`, saved and reloaded to confirm). It captures the inbox, settings and reports pages and the portal lookup page (`WP_PORTAL_PAGE`) at `light`, `dark` and `auto`. `auto` is driven two ways: the admin pages run with the user's admin colour set to `midnight` (Profile → Admin Color Scheme), and the portal is captured with `prefers-color-scheme` emulated as `dark` and again as `light`. When it finishes it restores the original theme settings and admin colour. PNGs land in `testing/extended/screenshots/<timestamp>/`.
- **Expect:** 13 files and no failures: 3 admin pages × 3 themes = 9, plus portal `light`, `dark`, `auto-dark` and `auto-light` = 4. Exit 1 means a capture, a DOM check or the restore failed; without `WP_PORTAL_PAGE` the 4 portal files are skipped.
- **Verify:** Open the PNGs and eye-check: no unreadable text, no broken contrast (light-on-light or dark-on-dark), no leftover light-mode borders/backgrounds in dark mode. Attach the dark and auto shots to the PR.
- **Manual supplement:** Also open the portal in a private (non-admin) window on a device set to a dark OS preference. Confirm `Portal → Theme = Auto` follows it.

### 7.5 — Dark sweep (4.2.3)

- **Do:** Walk the ten settings tabs, the inbox, the ticket editor, the portal submit form and the portal ticket view, in classic dark and violet dark. Then open Settings at 375 px wide with several API keys, rules, webhooks, canned replies and templates saved.
- **Expect:** dark sweep: ten settings tabs, inbox, editor, portal form and ticket view, classic and violet. Everything is readable, and the settings page never scrolls sideways; the API keys table scrolls inside its own labelled region.
- **Verify:** Playwright sections 93, 94 and 95 cover the computed contrast and the reflow; this step is the eye check.

### 7.6 — Inbox and legacy list indicators (4.2.3)

- **Do:** Make one unread ticket with an overdue SLA, and one read ticket close to its SLA. Open the inbox, then the legacy list (`?legacy=1`).
- **Expect:** The unread row shows a dot with hidden text "Unread". The SLA rows show a "SLA breach" or "SLA warning" pill. The legacy list shows the same indicators.
- **Verify:** Playwright section 96 covers the inbox; the legacy list is the eye check.

- [ ] Section 7 complete.

---

## Section 8 — Accessibility spot-check (≈5 min)

### 8.1 — Keyboard nav through the inbox

- **Do:** Tab through the inbox from the URL bar focus. Use only the keyboard.
- **Expect:** Visible focus ring on every interactive element. Skip-to-content link works if present. Drawer opens via Enter on a row.
- **Verify:** No "invisible" focus states. The only focus trap is the open drawer (by design): `Tab` stays inside it, `Esc` releases it and returns focus to the row.

### 8.2 — Screen-reader landmark sanity

- **Do:** Inspect the inbox in DevTools accessibility tree (Chrome DevTools → Accessibility → enable full tree).
- **Expect:** A single `main` landmark, named region for the left rail, name for the drawer when open.
- **Verify:** One `main`, a named region for the left rail, and a name on the drawer when it is open (`accessibility.md`, hard rule 7, lists the landmarks used).

- [ ] Section 8 complete.

---

## Section 8.5 — REST API happy-path smoke (v4.1+) (≈5 min — **scripted via curl or wp eval**)

This is the RC-level smoke for the v4.1.0 REST surface. Full E2E coverage is in Playwright sections 76–82 (`make e2e-docker`); this runbook section is a one-pass sanity check that nothing in the production-shaped environment broke between the dev stack and the RC site.

### 8.5.1 — Generate a write-scope API key

- **Do:** WP-admin → Helpdesk → Settings → Integrations → REST API keys. Label `rc-smoke-<date>`, scope Read + Write, no rate-limit override. Click Generate.
- **Expect:** Shown-once secret modal appears with a `swhk_…` token. Copy + close.
- **Verify:** Row appears in the existing-keys table with the expected scope.

### 8.5.2 — Create a ticket via REST

```bash
KEY=swhk_…             # the token from 8.5.1
SITE=https://your.site # the RC site URL

curl -sS -X POST "$SITE/wp-json/swh/v1/tickets" \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -d '{"subject":"RC smoke","body":"created via REST","requester_email":"rc-smoke@example.com","priority":"Medium"}'
```

- **Expect:** HTTP 201, JSON body with `id`, `subject`, `status`, `priority`, `requester`, `links.self`, `links.replies`.
- **Verify:** Response excludes `_swh_unread`, `_ticket_token`, `_swh_api_access_log` (allowlist invariant).

### 8.5.3 — List + filter

```bash
curl -sS -D - "$SITE/wp-json/swh/v1/tickets?per_page=5&priority=Medium" \
  -H "Authorization: Bearer $KEY" | head -30
```

- **Expect:** HTTP 200, `X-WP-Total` header populated, body is a JSON array.
- **Verify:** The ticket created in 8.5.2 appears.

### 8.5.4 — OpenAPI + Redoc

- **Do:** Open `$SITE/wp-json/swh/v1/openapi.json` in a browser tab.
- **Expect:** Valid JSON with top-level `openapi`, `info`, `paths` fields.
- **Do:** WP-admin → Tools → Helpdesk API Reference.
Run this check and the next one with other plugins off. If they must stay on, ignore requests from their asset handles: Elementor, for example, loads Google Fonts on every admin page (`elementor-one-admin-fonts-css`).
- **Expect:** Redoc viewer renders the full spec. No CDN warnings in the DevTools network tab — every request resolves against the WP host.
- **Do (4.2.3):** Reload the page with the network tab recording and save the list of hosts.
- **Expect:** No third-party host appears, and no web font is fetched. The only exception is WordPress-core Gravatar, if an avatar shows.

### 8.5.5 — Revoke the key

- **Do:** Back in Settings → Integrations → REST API keys, click Revoke on the smoke key.
- **Expect:** Row shows "Revoked …" state.
- **Verify:** Repeat the curl from 8.5.2 — must return HTTP 401 `swh_rest_auth_invalid`.

### 8.5.6 — Delete a revoked key (4.2.3)

- **Do:** Next to the revoked smoke key click Delete, then confirm in the "Delete key permanently?" dialog.
- **Expect:** Only revoked rows offer Delete. The row disappears and stays gone after a reload.

- [ ] Section 8.5 complete.

---

## Section 8.6 — Outbound webhooks against a real receiver (v4.2+) (≈5 min)

Sections 83–86 of the Playwright suite cover webhooks against a mock receiver in Docker. This step covers what a mock cannot: a real receiver outside the Docker test stack.

### 8.6.0 — Allow a test receiver (private-network site)

Webhooks refuse plain HTTP and private or loopback addresses, so a receiver on the dev host is refused. Skip this step if your receiver has a public HTTPS URL.

- **Do:** On the test site only, save this as `wp-content/mu-plugins/swh-test-receiver.php`, with your receiver's exact host name:
  ```php
  <?php
  // Test only. Remove after section 8.6.
  add_filter( 'swh_webhook_allowed_hosts', fn( $hosts ) => array_merge( $hosts, array( 'receiver.internal' ) ) );
  ```
- **Expect:** The host is matched exactly, with any port; there is no wildcard or CIDR. For that host the HTTPS and public-address checks are skipped. See [`swh_webhook_allowed_hosts`](../hooks.md#swh_webhook_allowed_hosts).
- **Warning:** The filter lets anyone who manages webhooks make the server send a request to that host. Remove it in 8.6.5.

### 8.6.1 — Test event reaches a real receiver

- **Do:** Open a temporary receiver (a request-capture page you control, or one on the dev host allowed in 8.6.0). Add a webhook for its URL under Settings → Integrations → Outbound webhooks. Copy the secret from the dialog.
- **Expect:** Saving shows "Enabled", and the receiver shows one `ping` request with the five `X-SWH-*` headers plus `Content-Type` and `User-Agent`.
- **Verify:** Recompute the signature from `X-SWH-Timestamp` and the raw body with the secret. It matches `X-SWH-Signature`.

### 8.6.2 — Real system cron delivers a ticket event

- **Do:** First check that a system cron is configured for the site, and that `DISABLE_WP_CRON` is `true` in `wp-config.php`. Otherwise a page visit can deliver the event and the test proves nothing about the system cron. Submit a ticket through the public form. Wait for the next cron run (one minute with a system cron).
- **Expect:** One `ticket.created` request arrives. Its `X-SWH-Delivery-ID` matches `delivery_id` in the body.

### 8.6.3 — Clean up

- **Do:** Delete the webhook and the test ticket.

### 8.6.4 — Pause and delete report their clean-up

- **Do:** Create a webhook for a receiver you can take offline (8.6.3 deleted the earlier one). Take the receiver offline and trigger some events so deliveries stay queued. Pause the webhook.
- **Expect:** The pause shows "Paused" and the log lists the queued rows as failed (`subscription_paused`). If a database error stops part of the clean-up, the screen instead shows a warning: "Paused. A few queued deliveries will be marked failed by the next run (within a minute)."
- **Verify:** After the warning on a pause, wait until the retry time of each queued delivery has passed (up to five minutes; a delivery in its retry delay is not picked up before it is due), then check that the log shows the rest as failed. This needs the dispatcher cron event, which is cleared when no webhook is enabled and nothing is sending. So keep a second, enabled webhook (any URL) while you test the pause; if the paused one was the only enabled webhook, enable or create another one first, which schedules the event again. Keep the paused webhook until you have checked this.
- **Then:** Delete the webhook. The webhook and its log are gone. If a database error stops part of the clean-up, the screen instead shows: "The webhook was deleted, but some of its delivery log could not be removed. ..."

### 8.6.5 — Remove the test receiver

- **Do:** Delete any webhook left from this section. If you added the mu-plugin in 8.6.0, save one more webhook for the same URL, delete `wp-content/mu-plugins/swh-test-receiver.php`, send a test event, then delete that webhook.
- **Expect:** The test event fails (`blocked_address` or `https_required` in the delivery log).
- **Verify:** `wp plugin list --status=must-use` no longer lists `swh-test-receiver`.

- [ ] Section 8.6 complete.

## Section 8.7 — Upgrade from an old version (v4.2.1+) (≈10 min)

Unit tests fake the database. This step checks a real update from an old release.

### 8.7.0 — Set up a disposable 4.0.1 site and a snapshot

Run this on your own machine with Docker, in an empty folder. Never use the shared dev site. The passwords are throwaway and the site listens on `127.0.0.1` only.

```bash
gh release download v4.0.1 -R seanmousseau/Simple-WP-Helpdesk -p simple-wp-helpdesk.zip
docker network create swh-upg
docker run -d --name swh-upg-db --network swh-upg -e MARIADB_DATABASE=wp -e MARIADB_USER=wp \
  -e MARIADB_PASSWORD=wp -e MARIADB_ROOT_PASSWORD=root mariadb:11.4
docker run -d --name swh-upg-wp --network swh-upg -p 127.0.0.1:8089:80 -e WORDPRESS_DB_HOST=swh-upg-db \
  -e WORDPRESS_DB_USER=wp -e WORDPRESS_DB_PASSWORD=wp -e WORDPRESS_DB_NAME=wp wordpress:latest
upg() { docker run --rm --network swh-upg --volumes-from swh-upg-wp --user 33:33 -e WORDPRESS_DB_HOST=swh-upg-db \
  -e WORDPRESS_DB_USER=wp -e WORDPRESS_DB_PASSWORD=wp -e WORDPRESS_DB_NAME=wp wordpress:cli wp "$@"; }
sleep 30   # wait for the database
upg core install --url=http://localhost:8089 --title=CLAUDE-TEST-upgrade --admin_user=admin \
  --admin_password=CLAUDE-TEST-pass --admin_email=admin@example.com --skip-email
docker cp simple-wp-helpdesk.zip swh-upg-wp:/var/www/html/swh-4.0.1.zip
upg plugin install /var/www/html/swh-4.0.1.zip --activate
```

After you have added the data a step needs (still on 4.0.1), take the snapshot:

```bash
docker exec swh-upg-db mariadb-dump -uroot -proot wp > swh-upg-snapshot.sql
```

To go back to it, restore the database and the old plugin:

```bash
docker exec -i swh-upg-db mariadb -uroot -proot wp < swh-upg-snapshot.sql
upg plugin install /var/www/html/swh-4.0.1.zip --force
```

When section 8.7 is done: `docker rm -f -v swh-upg-wp swh-upg-db && docker network rm swh-upg`.

### 8.7.1 — Update a 4.0.1 site

- **Do:** On the site from 8.7.0 (`http://localhost:8089/wp-admin`; `upg` stands for `wp` on it): (1) add the data for 8.7.3 and 8.7.4 (below); (2) create a ticket and assign it in the inbox, then take the snapshot; (3) upload the current version's ZIP over it (Plugins, Add New, Upload Plugin, Replace current with uploaded); (4) open any admin page.
- **Expect:** The ticket shows its assignee in the inbox and in the ticket editor.
- **Verify:** `wp option get swh_db_version` prints the new version, `wp option get swh_settings_version` prints `4.1.0`, and `wp option get swh_assignee_merge_v1` prints `1`.

### 8.7.2 — Events and screens

- **Do:** Run `wp cron event list`. Open Reports and Settings.
- **Expect:** The four hourly events `swh_autoclose_event`, `swh_retention_tickets_event`, `swh_retention_attachments_event` and `swh_sla_check_event` are listed. Both screens load without a notice.

### 8.7.3 — Damaged attachment list in Site Health (v4.2.3)

- **Before the snapshot (8.7.0):** Make an old ticket with a cut-off attachment list. The value needs a `/`, or it is not treated as a list of files:
  ```bash
  ID=$(upg post create --post_type=helpdesk_ticket --post_status=publish --post_title=CLAUDE-TEST-damaged \
    --post_date='2020-01-01 00:00:00' --porcelain)
  upg post meta update "$ID" _ticket_attachments 'a:1:{i:0;s:99:"https://example.com/cut'
  ```
- **Do:** On the updated site, set attachment retention to 30 days (Settings → Tools), run `upg eval 'swh_process_retention_attachments();'`, then open Tools > Site Health.
- **Expect:** The Status tab shows "Helpdesk attachment lists" under recommended improvements, with an edit link for the ticket and the text about the `uploads/swh-helpdesk` folder.

### 8.7.4 — Old CSAT ratings on updated sites (v4.2.3)

- **Before the snapshot (8.7.0):** In the settings, rename the closed status to `Done`. Make two tickets with a rating, one reopened and one closed:
  ```bash
  for s in Open Done; do
    ID=$(upg post create --post_type=helpdesk_ticket --post_status=publish --post_title="CLAUDE-TEST-csat-$s" --porcelain)
    upg post meta update "$ID" _ticket_status "$s"
    upg post meta update "$ID" _ticket_csat 5
  done
  ```
- **Do:** Update to the version under test (8.7.1) and open any admin page. `upg post meta get <ID> _ticket_csat` reads a rating.
- **Expect:** The rating on the reopened ticket is gone. The rating on the ticket in the renamed closed status is kept.
- **Verify:** `tests/Integration/Installer/StaleCsatCleanupTest.php` covers the same cases.

- [ ] Section 8.7 complete.

## Section 8.8 — Ticket version race on three databases (v4.2.3) (≈2 min)

The version claim and the field write commit together (invariant #18). A mocked database cannot show a deadlock or a half-written read, so this runs on real servers.

### 8.8.1 — Race tests on MySQL 8.0, MariaDB 10.6 and MariaDB 11.4

- **Do:** Open the release PR's `integration` CI job (one leg per database) and read the `TicketTransactionRaceTest` results. To run it yourself: `make test-integration-docker` (MySQL) or `vendor/bin/phpunit --configuration phpunit-integration.xml --filter TicketTransactionRaceTest` against another server.
- **Expect:** All eight tests pass on every leg: one winner in each of 50 pairs, no deadlock (1213) or lock timeout (1205), a reader on another connection never sees the new version with the old fields, and a failed or rolled-back write leaves the ticket as it was.
- **Verify:** Playwright section 77 repeats the race over HTTP (20 pairs, a polling reader, two racing closes and one `ticket.closed` delivery).

## Section 9 — Post-run cleanup (≈2 min)

- **Do:** Run `python3 testing/extended/cleanup.py --confirm`.
- **Expect:** Script reports how many `CLAUDE-TEST-` tickets it deleted and how many test mailbox messages it expunged.
- **Verify:** Inbox no longer shows any `CLAUDE-TEST-` titles. The test mailbox's INBOX no longer holds the round-trip test messages.

- [ ] Section 9 complete.

---

## Sign-off block (paste into RC PR description)

```
Extended Test Plan — RC Sign-Off
================================
Date          : YYYY-MM-DD
Operator      : <github-username>
Plugin version: <X.Y.Z>
WP version    : <site's WP version at run time>
Branch        : <release/vX.Y.Z>
Commit        : <git rev-parse HEAD>

Section results:
[ ]  1. Auth and access control
[ ]  2. Inbound-email webhook (scripts: webhook_roundtrip.py)
[ ]  3. Outbound email deliverability (scripts: email_delivery_check.py)
[ ]  4. Portal flow
[ ]  5. Admin inbox surfaces
[ ]  6. Settings (each of 10 tabs)
[ ]  7. Reports + dark mode visual
[ ]  8. Accessibility spot-check
[ ]  9. Post-run cleanup

Findings:
- <none / list any failures, partial passes, deferred items>
- 5.3 creating a saved view: N/A in 4.2.x (no inbox UI to create one)

Screenshots attached:
- light-mode-inbox.png
- dark-mode-inbox.png
- auto-mode-inbox.png
- reports-kpis.png
- <any failure shots>

Approval: I, <github-username>, have completed every section above
and confirm the RC is shippable to main.
```

---

## What's NOT in this runbook (and why)

- **Cron jobs** — automated tests cover the early-return guards and lock semantics. Manual verification of a 24-hour autoclose window or a 7-day retention sweep isn't practical inside a 90-minute runbook. If you suspect a cron regression, file a separate issue and probe with `wp cron event run swh_autoclose_event`.
- **Migration** — settings migration from v3 → v4 is unit-tested (`SettingsMigrationTest`). The runbook doesn't repeat the migration on a fresh install because the dev WP is long past v4.0.
- **Multisite** — the dev WP is single-site. Multisite verification needs its own throwaway environment when we get to v4.2+.
- **Browser matrix** — Chromium-only here. Firefox/Safari is owned by per-push CI (which today only runs Chromium too — that's a separate gap, not this runbook's problem).
- **i18n / RTL** — out of scope until the plugin actually ships a translation; mentioned for completeness.

## Maintenance

Every PR that adds a user-visible feature must also update this runbook. The PR template (per the matrix migration plan, PR 6) will include a checkbox: "If this PR adds a feature, the RC runbook has a step for it." A red cell in the test-coverage matrix's L4 column whose feature is not also covered by a runbook step is a process bug — fix the runbook before merging.
