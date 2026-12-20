# Contract: Anti-Spam

Spam defense for the public forms. The new ticket form has the full check, including the CAPTCHA. The other forms have the honeypot check at most. Four methods, all verified on the server.

> Touch this contract before adding a new method, changing where verification runs, or relaxing where it applies.

---

## Methods

Operator selects one in **Settings → Anti-Spam → Method**:

| Method (`swh_spam_method`) | Provider | Verification |
|---|---|---|
| `none` | — | No spam check |
| `honeypot` | — | Hidden field check |
| `recaptcha` (v2 checkbox) | Google reCAPTCHA v2 | POST to `recaptcha.google.com/recaptcha/api/siteverify` |
| `recaptcha` + `swh_recaptcha_type = enterprise` | Google reCAPTCHA Enterprise | POST to `recaptchaenterprise.googleapis.com`; score-based |
| `turnstile` | Cloudflare Turnstile | POST to `challenges.cloudflare.com/turnstile/v0/siteverify` |

---

## Where it applies

Every action also has a nonce and a rate limit. The honeypot column applies only when the spam method is honeypot: with reCAPTCHA, Turnstile or none, `swh_check_antispam()` does not check the honeypot field, even where the table says Yes. Do not rely on it there.

| Action | Honeypot check | CAPTCHA | Code |
|---|---|---|---|
| Submit a new ticket | Yes | **Yes** | `swh_check_antispam( true )` |
| Look up tickets | Yes | No | `swh_check_antispam( false )` |
| Reply (portal, both layouts) | Yes | No | `swh_check_antispam( false )` |
| Reopen (classic form) | Yes | No | `swh_check_antispam( false )` |
| Close, reopen (portal v2) | Yes | No | `swh_check_antispam( false )` (honeypot only, no CAPTCHA) |

The portal has no CAPTCHA because clients reach it through the private link to their ticket, and neither portal page shows one. Someone who has a ticket link can therefore post replies on that ticket, at most one every 30 seconds per IP address.

The portal reply and reopen forms do not print the honeypot field. The check there only stops a bot that sends `swh_website_url_hp` anyway. Portal v2 close and reopen run the same `swh_check_antispam( false )` check (4.2.3), after the rate-limit lock; a refusal releases the lock. The header menu form has no honeypot field either.

Removing a check from this table is a regression. A form that calls `swh_check_antispam( true )` must show the CAPTCHA; otherwise every submission is rejected.

---

## Configuration storage

| Option | Method that uses it |
|---|---|
| `swh_spam_method` | All — selector |
| `swh_recaptcha_site_key` | reCAPTCHA |
| `swh_recaptcha_secret_key` | reCAPTCHA v2 |
| `swh_recaptcha_type` | reCAPTCHA (`v2` or `enterprise`) |
| `swh_recaptcha_project_id` | reCAPTCHA Enterprise |
| `swh_recaptcha_api_key` | reCAPTCHA Enterprise |
| `swh_recaptcha_threshold` | reCAPTCHA Enterprise (0.0–1.0; below = spam) |
| `swh_turnstile_site_key` | Turnstile |
| `swh_turnstile_secret_key` | Turnstile |

Default `swh_spam_method` is **`honeypot`** — zero-friction protection out of the box, no keys required. The other options (reCAPTCHA, Turnstile) are opt-in once the operator saves their keys. Selecting a method without saving keys results in the form rejecting submissions (fail-closed).

---

## Honeypot

Hidden field named like a real field but invisible to humans. Bots that auto-fill every field get caught. Zero user friction; no third-party network call.

- Field: `swh_website_url_hp` (intentionally plausible-looking).
- Rendered with inline CSS `position:absolute;left:-9999px;height:0;width:0;` plus `tabindex="-1"`.
- Submission with the field populated → reject with the configured "Spam Check Failed" message.

Honeypot is the recommended default for low-spam sites.

---

## reCAPTCHA v2 (checkbox)

Standard Google v2. Renders the "I'm not a robot" checkbox; submission body must include `g-recaptcha-response`. Server verifies via siteverify.

- We add the user's IP (`swh_get_client_ip()`) to the verification payload.
- A non-200 response from Google is treated as a verification failure (fail-closed).
- Network timeout: 5 seconds.

---

## reCAPTCHA Enterprise

Score-based. Browser produces a token; server creates an assessment via the Enterprise API; result includes a risk score 0.0–1.0.

- Score below `swh_recaptcha_threshold` → reject as spam.
- Default threshold: 0.5.
- Operator-tunable per their tolerance.
- Same fail-closed behavior on network errors.

---

## Cloudflare Turnstile

Privacy-friendly CAPTCHA — Cloudflare claims no third-party cookies, minimal data collection. Same flow as reCAPTCHA v2: token in `cf-turnstile-response`, server-verified via siteverify.

- We send the user's IP to Turnstile.
- Network timeout: 5 seconds.
- Fail-closed on errors.

---

## Invariants

1. **Server-side verification only.** Client-side claims are advisory — every form handler re-verifies on the server before any DB write.
2. **Fail-closed on provider errors.** If the verification HTTPS request fails or times out, the submission is rejected. Never silently succeed.
3. **No bypass for logged-in users.** Anti-spam runs even when a WP user is logged in. The table above applies to them too.
4. **The CAPTCHA protects the new ticket form only.** See [Where it applies](#where-it-applies).
5. **Keys are read at request time**, not cached. Operator can rotate keys mid-flight.
6. **No fallback to a different method on failure.** If reCAPTCHA's API is down, the form is broken — we don't quietly degrade to honeypot. Operators are responsible for picking a method that works for their site.
7. **Anti-spam UI never blocks accessibility flows.** Both reCAPTCHA and Turnstile widgets are operated by their vendors; our wrapper does not interfere with their keyboard / screen-reader support.

---

## CSP / domain allowlist

For operators with Content Security Policy headers, the following domains must be allowed:

- reCAPTCHA: `https://www.google.com`, `https://www.gstatic.com`, `https://recaptchaenterprise.googleapis.com`
- Turnstile: `https://challenges.cloudflare.com`

Documented in end-user `docs/troubleshooting.md`.

---

## Failure modes

| Scenario | Behavior |
|---|---|
| Method = `none`, submission has data | Accepted (operator chose no protection) |
| Honeypot triggered | Rejected; "Spam Check Failed" message |
| reCAPTCHA token missing (new ticket form) | Rejected |
| reCAPTCHA verification times out (>5s) | Rejected (fail-closed) |
| reCAPTCHA Enterprise score < threshold | Rejected |
| Turnstile token missing (new ticket form) | Rejected |
| Portal reply with reCAPTCHA or Turnstile selected | Accepted without a CAPTCHA; no request goes to the provider |
| Portal reply rejected by the honeypot check | Nothing saved; the client can send again at once |
| Operator configured a method but did not save keys | Form posts → rejected with a generic error; logged with a clearer message under WP_DEBUG |

---

## What integrators may rely on

- The checks in [Where it applies](#where-it-applies) always run.
- Verification is server-side and fail-closed.
- Honeypot stays available as a zero-network-dependency option.

## What integrators may NOT rely on

- The exact form-field name of the honeypot (it can change in any release).
- The wire format of provider verification responses — we own that surface.

---

## Routing

| Touching … | Read also |
|---|---|
| Adding a method | This doc + `config-reference.md` + `security-model.md` |
| Changing what forms anti-spam applies to | This doc + `contract-portal.md` + `contract-ticket-lifecycle.md` |
| Touching verification HTTP calls | This doc + `security-model.md` |
| Changing keys or threshold storage | This doc + `data-dictionary.md` |
| UI work on the spam selector | `design-guide.md` + this doc |
