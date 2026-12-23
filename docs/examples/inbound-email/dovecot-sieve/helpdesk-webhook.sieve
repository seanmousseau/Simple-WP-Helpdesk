# Sends mail for the helpdesk address to the Simple WP Helpdesk inbound webhook.
# Load it as a global "before" script; see ../README.md.
require ["vnd.dovecot.pipe", "copy"];

# X-Original-To keeps the address the sender wrote to, before alias rewriting.
if header :is "X-Original-To" "support@example.com" {
    # If the address is delivered to several mailboxes, this script runs once per
    # mailbox. The Delivered-To test makes the webhook run for one of them only.
    if header :is "Delivered-To" "agent@example.com" {
        # :copy keeps the message in the mailbox. :try keeps delivery going if the
        # adapter fails.
        pipe :copy :try "webhook-notify.py";
    }
}
