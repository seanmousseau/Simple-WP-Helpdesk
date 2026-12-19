# Simple WP Helpdesk v4.2.2 — release artifacts

When the `v4.2.2` tag is pushed, the GitHub `release.yml` workflow builds `simple-wp-helpdesk.zip` and attaches it to the GitHub Release. The ZIP is not kept in this folder.

## What ships

**v4.2.2 — Concurrency & security**

- **Ticket versions:** two people saving the same ticket at the same moment now get one save and one conflict (`409`), never two saves or a server error.
- **Webhooks:**
  - Simultaneous webhook edits, deliveries, pauses and resumes no longer overwrite each other.
  - An event stored before a webhook was resumed is not sent afterwards.
- **Uploads:**
  - New uploads get a random suffix on their stored name. Downloads and emails still show the original name.
  - An old link to a file that retention deleted can no longer open another ticket's file.
- **Developer tooling:** the open code-scanning and Dependabot alerts are cleared. None of this ships in the plugin.

The full list is in [`CHANGELOG.md`](../../CHANGELOG.md) under `[4.2.2]`.

## Before you update

Make a backup first. The update changes how some existing data is handled:

- **Upload names:** uploads stored from now on get a random suffix. Files uploaded before this version keep their names.
- **Integrations sending `expected_version`:** a REST `PATCH` that mixes valid and invalid fields is now refused whole with `400`, and nothing is stored.
- **Integrations watching for errors:** a database error while a version is being claimed now returns `500` with the code `swh_rest_server_error`. It no longer looks like a `409` conflict.
- **Paused webhooks:** events stored before a webhook was resumed are marked failed as `subscription_paused`. They are not sent.

## Install

Download the ZIP from the [GitHub Release page](https://github.com/seanmousseau/Simple-WP-Helpdesk/releases/tag/v4.2.2). Upload it under **Plugins → Add New → Upload Plugin**. Sites that already run the plugin are offered the update in the dashboard.

## Docs

- Receiving webhooks: <https://seanmousseau.github.io/Simple-WP-Helpdesk/developer/webhooks.html>
- Full documentation: <https://seanmousseau.github.io/Simple-WP-Helpdesk/>
