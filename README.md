# AI4D Topics — WordPress Plugin

WordPress plugin that calls the AI4D topic-extraction backend on article publish, stores topics in post meta, and renders them on the public article page.

**Spec:** see `docs/superpowers/specs/2026-05-24-wp-plugin-topic-extraction-design.md` in the `ai4deliberation-backend` repo.

## Requirements

- WordPress ≥ 5.0
- PHP ≥ 7.4
- A reachable topic toolkit exposing `POST /api/topics/extract-conversation` and `GET /api/topics` (direct mode), or the AI4D gateway with the toolkit registered as `topic-toolkit` (`POST /api/v1/tools/topic-toolkit/extract`, `GET /api/v1/tools/topic-toolkit/taxonomy`).
- For similar articles: the toolkit's `GET /api/articles/wordpress-opengov/{id}/similar` (direct mode), or the gateway's `GET /api/v1/tools/topic-toolkit/similar-articles` (the gateway's registry must allow that read for the platform).
- A working WP-Cron, when any switch of [Consultations and similar articles](#consultations-and-similar-articles) is on.

## Install (production)

1. Build a zip of the plugin folder: `bash scripts/build-zip.sh`.
2. In WP admin: Plugins → Add New → Upload Plugin → choose the zip → activate.
3. Go to Settings → AI4D Topics and configure:
   - Connection mode (default: Direct to the toolkit) and its URL: the Toolkit URL (e.g. https://api.example.com), or, via the gateway, the Gateway URL and key (see [Direct or via the gateway](#direct-or-via-the-gateway))
   - Post type (default: `post`)
   - Include tag (leave empty unless articles have a specific tag)
   - Exclude tags (default: `deliberation`)
   - Display shape, top-N, header (defaults are sensible)
4. **Optional but recommended for first run on a new site:** enable Dry-run mode, publish a test article, check `Tools → AI4D Topics Log` to verify the plugin would have processed it correctly, then disable Dry-run.

## Development setup

This project runs entirely inside Docker — no need to install PHP, Composer, or MySQL on the host machine.

**Prerequisites:** Docker + Docker Compose.

```bash
git clone <repo-url> ~/Documents/konnekt/ai4d-topics-wp
cd ~/Documents/konnekt/ai4d-topics-wp
make install            # Build PHP container + install Composer deps (one-time)
make install-wp-tests   # Set up WP test framework (one-time)
make test               # Run the test suite
make shell              # Open a bash shell inside the PHP container
make down               # Stop containers
make clean              # Nuke everything (containers, volumes, vendor/)
```

For interactive in-browser testing (separate from the test suite), `@wordpress/env` is an option but is not required:

```bash
npm install -g @wordpress/env
echo '{"core": "WordPress/WordPress#trunk", "plugins": ["."]}' > .wp-env.json
wp-env start
```

## Smoke-test checklist

Run on every fresh deployment:

- [ ] Activate the plugin in WP admin; no PHP warnings appear.
- [ ] Open Settings → AI4D Topics; defaults populate; mode is Direct; the Toolkit URL field is empty by default.
- [ ] Set the Toolkit URL and save.
- [ ] Publish a test article (matching post type, no excluded tags).
  - Check the article edit screen metabox — should show topics within 1-3 seconds.
  - Check the public article page — topics appear just above the article body.
  - Check `Tools → AI4D Topics Log` — a `success` event for the post.
- [ ] Simulate backend unavailability:
  - Block outbound network or use a non-existent Toolkit URL.
  - Publish another article.
  - Verify article page still renders cleanly (no topics block, no errors).
  - Check the article edit screen — metabox shows the failure reason.
  - Check `Tools → AI4D Topics Log` — a `failure` event.
- [ ] Click "Re-extract topics" on a previously-failed article (after restoring backend) — verify it succeeds.
- [ ] Open `Tools → AI4D Topics Bulk`; choose "All eligible articles" → click **Preview** — the count excludes `deliberation`-tagged posts. Click **Start** — the progress bar reaches 100% / `done`; confirm a `deliberation`-tagged post got no topics written.
- [ ] Deactivate the plugin — public article pages still load; topic blocks vanish; post meta is preserved.
- [ ] Reactivate — previously extracted topics re-appear on public pages.
- [ ] Uninstall (Plugins → Delete) with default `keep_meta` mode — plugin folder removed; post meta preserved.

## Configuration reference

| Setting | Default | Notes |
|---|---|---|
| Connection mode | Direct | `direct` (to the toolkit) or `gateway` (via the AI4D gateway); key `connection_mode` |
| Toolkit URL | (empty) | Direct mode. Full base URL, no path (e.g. `https://api.example.com`); trailing slash stripped automatically; key `backend_url` |
| Toolkit key | (empty) | Direct mode, optional (the toolkit has no key yet); sent as `X-API-Key` when set |
| Gateway URL | (empty) | Via the gateway. Full base URL, no path (e.g. `https://gw.example.com`, not `…/api/v1`); trailing slash stripped automatically |
| Gateway key | (empty) | Via the gateway. The platform key issued by the gateway; sent as `X-Gateway-Key` |
| Post type | `post` | Single post type to watch |
| Include tag | (empty) | If set, post must have this tag to be processed |
| Exclude tags | `deliberation` | Comma-separated; takes precedence over Include tag |
| Allowed statuses | `publish` | Status transitions that trigger extraction |
| Allowed authors | (any) | Empty = any author; otherwise list of user IDs |
| Dry-run mode | off | Logs would-have-processed events without API calls |
| Display shape | `compact` | One of: `compact`, `hierarchy`, `chips`, `parents_only` |
| Top N (chips) | 5 | Range 1-20 |
| Show header | yes | Toggle the header above the topics block |
| Header text | `Θεματικές ενότητες` | Plain text only |
| On uninstall | `keep_meta` | Or `remove_everything` |

Keys are write-only: the settings page never shows a stored key, only whether one is set. Saving with the key field empty keeps the stored key; tick **Clear stored key** to remove it. A key may contain only printable ASCII characters, no spaces or line breaks; an invalid key is not saved and the stored one is kept.

## Direct or via the gateway

- **Direct to the toolkit** (the default, and what an upgraded site uses): extraction calls `POST {Toolkit URL}/api/topics/extract-conversation`, the topic list calls `GET {Toolkit URL}/api/topics`.
- **Via the AI4D gateway**: the same two calls go to `POST {Gateway URL}/api/v1/tools/topic-toolkit/extract` and `GET {Gateway URL}/api/v1/tools/topic-toolkit/taxonomy`, with the gateway key. Extraction on publish, bulk re-extract and the topic list all go through the gateway; nothing talks to the toolkit directly.

Both groups of settings are kept whichever mode is selected, so switching never clears a URL or a key, and it applies from the next call (even in the middle of a bulk run). With the gateway selected but its URL or key empty, extraction is skipped with `gateway_not_configured`; it never falls back to direct.

**The way back:** select **Direct to the toolkit** and save. Nothing has to be re-entered.

## Consultations and similar articles

New in 0.2.0. Every switch below is **off** after an upgrade: with them off the plugin sends exactly what 0.1.12 sent, schedules no background work and shows nothing new. Only the safety nets are on from the upgrade (a save never fails because of the plugin; the "toolkit unavailable" pause; pages and saves never fetch the topic list themselves).

### Settings

Settings → AI4D Topics, section "Consultations and similar articles":

| Setting | Default | Notes |
|---|---|---|
| Send consultation | off | Send the consultation (`group`) each article belongs to, so suggestions can leave out the article's own consultation. Key `send_groups` |
| Send titles | off | Send the post title (`title`) with the text. Switch on only after the toolkit profile is rebuilt from title and body. Key `send_titles` |
| Background post types | (none) | Post types sent **only** by the background runner, never on save (the pilot: `ogd_article`). A type that is stored but not registered right now (its plugin deactivated) is kept and shown as "not registered right now; kept"; it is skipped until it is registered again. The inline Post type can't be one of them. Key `background_post_types` |
| Consultation tag | `deliberation` | Tag slug marking posts that are consultations; the Query Loop in such a post defines its articles. Key `consultation_tag` |
| Consultation parent page | none | Published pages directly under this page are consultations, in addition to posts with the consultation tag. Their articles are read from the page's Query Loop. Ignored while pages are processed as articles. Key `consultation_parent_page` |
| Skip titles | (none) | One title per line. Articles with these titles are never sent and never suggested; case, Greek accents and spacing are ignored. Key `skip_titles` |
| Show similar articles | off | Show the "similar articles" block under each article; it shows only while Send consultation is on. Key `similar_show` |
| Include articles from the same consultation | off | Also suggest articles from the article's own consultation. Key `similar_same_show` |
| Items from the same consultation | empty (2) | 1-5; empty means 2. Key `similar_same_count` |
| Same-consultation heading | `Σχετικά άρθρα από την ίδια διαβούλευση` | Plain text. Key `similar_same_header_text` |
| Minimum percentile (same consultation) | Toolkit default | `90`, `95`, `99` or `99.9`. For tuning only. Key `similar_same_min_percentile` |
| Items from other consultations | empty (3) | 1-5; empty means 3. Key `similar_count` |
| Other-consultations heading | `Σχετικά άρθρα από άλλες διαβουλεύσεις` | Plain text; followed by the AI-disclosure label. Key `similar_header_text` |
| Minimum percentile (other consultations) | Toolkit default | `90`, `95`, `99` or `99.9`, forwarded as `min_percentile`. For tuning only. Key `similar_min_percentile` |
| Never suggest from other consultations: titles starting with | none | One per line, e.g. `ΜΕΡΟΣ`. Case and accents are ignored; the prefix must end at a space or punctuation. Applies to other consultations only. Key `similar_exclude_prefixes` |

Next to Send consultation, Send titles and Background post types the page shows how many articles are eligible; changing one of them re-sends those articles in the background. After saving, a notice says how many articles are now out of date.

**Which consultation an article belongs to:** its parent post, if it has one (OpenGov articles: the `ogd_deliberation`); otherwise the published post tagged with the consultation tag, or the published child page of the Consultation parent page, whose Query Loop lists it. An article listed by two consultations gets no consultation and is listed as ambiguous in the status view. A Query Loop that doesn't narrow the list (no tag, category, author, search or post filter: "latest posts") is not used and is flagged. A Query Loop inside a synced pattern (reusable block) in the consultation body is followed too, if the pattern is published and not password-protected.

**Consultation pages (0.3.1):** with **Consultation parent page** set, each published page directly under it is a consultation too, and its Query Loop lists the articles; grandchildren are not included. This works together with the tagged-post rule: tagged posts and child pages are both consultations. Publishing, moving, editing or unpublishing such a page, the parent page or a synced pattern schedules a background pass after 5 minutes (while the background runner is active). The setting is ignored while pages are processed as articles.

**The background runner** is active as soon as one switch is on (Send consultation, Send titles, Show similar articles, or a background post type). It sends articles that are out of date (never sent, or their text, title or consultation changed) one at a time, then refreshes their similar-article suggestions. It runs on WP-Cron only when something changed, plus once a day. A pass starts a call only while the time since its request began plus that call's timeout is at most 45 s, so it starts no new call after about 15 s in direct mode (30 s extract timeout) or 10 s via the gateway (35 s). With Include articles from the same consultation on, a suggestion refresh reserves two 10 s requests, so a pass starts its first refresh only up to about 25 s after its request began (35 s with the switch off). A pass that starts too late for its first call (other cron events ran first) tries again in 60 s, and the third such pass in a row makes one call anyway. It does not send while Dry-run is on or the active connection isn't configured. Suggestions are fetched while the runner is active even with Show similar articles off, so they can be reviewed in the metabox first; "Re-extract" in the metabox also fetches them, with every switch off.

**The block** appears under the article text only when Show similar articles is on, the toolkit has set a default threshold (until it has, nothing shows), and at least one suggested article is still published, of a processed type, not skipped and not in the same consultation (with Include articles from the same consultation on, see below: a first section from the article's own consultation, without the consultation line). Each item links to the article and names its consultation. Pages never call the toolkit; they read what the runner stored.

### Same consultation

New in 0.3.0, off after an upgrade. With **Include articles from the same consultation** on, the block has two sections: articles from the same consultation first, then articles from other consultations. Each section has its own item count (empty = 2 / 3), heading and minimum percentile. A section with no items is hidden; if both are empty there is no block.

The background runner makes two requests per article that has a consultation, so a full refresh makes about twice as many requests; never on page load or save. The articles directly before and after the current one in the consultation's listing are skipped. The "Never suggest from other consultations: titles starting with" field (e.g. `ΜΕΡΟΣ`, `ΚΕΦΑΛΑΙΟ`) applies to the other-consultations section only, which shows at most one item per consultation (both also with the switch off). The Re-extract click in the metabox fetches only the other-consultations part; the next background pass fetches the same-consultation part.

### Switching on (in this order, at a quiet time)

1. **Skip titles, background types, consultations:** set Skip titles (the pilot: `Γενικές Παρατηρήσεις`, `Γενικά σχόλια`), tick `ogd_article` under Background post types, and switch on Send consultation. Save. Watch the status view: every eligible article goes through in the background (the pilot has about 200 articles as of December 2026; at about 7 extracts per gateway pass the backfill takes about 30 passes, and each pass needs a page visit to start WP-Cron, so on a low-traffic site use "Run now" on the status view). The consultations table should show plausible member counts and no ambiguous articles. Review the suggestions in a few metaboxes.
2. **Titles (later):** once the toolkit's title + body profile is built and active, switch on Send titles. Every article is re-sent in the background.
3. **Same consultation (later):** switch on Include articles from the same consultation, set the same-consultation minimum percentile to 99 and the other-consultations one to 99.9, put `ΜΕΡΟΣ` and `ΚΕΦΑΛΑΙΟ` in the prefix field, and leave both item counts empty. Save, wait for one runner pass, then check the metabox of a few articles.
4. **Show the block:** once the toolkit's default threshold is set, switch on Show similar articles, then check a few article pages.

Each step is undone by switching its setting off: sending stops, the block disappears. Stored meta is harmless and stays.

### Status view

Tools → AI4D Topics Bulk, section "Background sending":

- whether the runner is active, and if not, why (no switch on, Dry-run, connection not configured);
- the last pass (time, status, sent, failed, skipped, suggestions refreshed) and the next scheduled run;
- any pause: sending paused until, toolkit marked unavailable until, suggestions paused until;
- out of date (and how many are waiting for a retry), refused, "(possible systemic refusal)" while the runner suspects one, suggestions refreshed (count, time);
- **Run now**: runs passes from the browser (same code, same lock) until nothing is out of date, for hosts where WP-Cron stalls. It stops with a message on a pass that makes no progress, a pause, or a lock held elsewhere;
- **Retry failed**: clears the refused and retry-waiting marks on all articles and the sending pause (not the 5-minute "toolkit unavailable" mark), and schedules a pass;
- the consultations table (ID, title, kind: Query Loop, Query Loop (page) or parent, articles, warning; warnings about the Consultation parent page - missing, not published, or ignored while pages are processed as articles - appear above the table), ambiguous articles, articles sent but with no similarity row at the toolkit, and the last errors from the log.

**Failures.** A timeout, connection error, 5xx or proxy page marks the toolkit unavailable for 5 minutes (saves in that time record `toolkit_unavailable` without calling it) and gives the article a retry after 5 min, 30 min, 2 h, then daily; 3 failures in a row pause sending for 15 minutes. A refusal (the toolkit's own 4xx) is not retried until the article changes; 3 refusals in a row that aren't the same articles as last time are treated as a possible systemic refusal: their refusals are cleared and sending pauses (15 min, then 1 h, then 6 h).

### Reason codes

New in the log, the metabox and the posts column:

- `plugin_error`: an error inside the plugin while sending; the save went through and the article's topics are kept. The log row says what failed.
- `toolkit_unavailable`: a save didn't call the toolkit because it was marked unavailable after a failed call less than 5 minutes ago; topics kept. The runner re-sends the article when the toolkit answers (with the runner off: Re-extract).
- `skipped: empty_body`: nothing left to send after removing markup (only while the runner is active).
- `skipped: title_skipped`: the title is in Skip titles (only while the runner is active).

### Runner log rows

In Tools → AI4D Topics Log:

- `runner`: one row per pass that sent, failed or refreshed something: `sent N, failed N, skipped N, suggestions N`. Successes and skips in a pass get no row of their own; each failure still does (`failure`).
- `warning`: `runner_no_progress: …` (work was due but no call could start; next pass in 15 min); `runner: 3 failures in a row, paused 15 min`; `runner: N articles refused in a row (…), possible systemic refusal; …`; `runner: articles … refused individually; kept as refused`; `similar-articles call failed…; suggestions paused N min` (one row per pause).
- `failure`: `runner_crashed (article N)`: a pass found that a call on that article never finished (PHP was killed); the article gets its next retry time.
- `runner_error`: `runner pass failed (N in a row): …`, or an error in a trigger or in the runner's own bookkeeping.

### WP-Cron must run

The runner, the daily refresh and the topic-list refresh are WP-Cron events. WP-Cron runs on page visits, so a site with traffic needs nothing; on a quiet site, or with `DISABLE_WP_CRON` set, a system cron must call `wp-cron.php` (or `wp cron event run --due-now`). Check Tools → Site Health: a "scheduled event has failed" or "is late" message, or a failed loopback request, means the runner won't run on its own. The status view's "Next scheduled run" staying in the past says the same; **Run now** works meanwhile.

## Bulk re-extract

`Tools → AI4D Topics Bulk` re-extracts topics across many articles at once — e.g. after changing the Toolkit URL, switching the connection mode, or a taxonomy-version bump. Two modes:

- **Already-extracted articles only** — refresh every post that already has stored topics.
- **All eligible articles** — backfill the whole catalog.

Both honor the same eligibility rules as on-publish extraction, so excluded (e.g. `deliberation`-tagged) articles are never enqueued or modified. Click **Preview** first to see how many articles will be processed vs. excluded by tag. **Start** runs the batch with a live progress bar; the run is durable — you can close the tab and **Resume** later, or **Cancel** at any time. Admin-only (`manage_options`); per-article failures are logged to `Tools → AI4D Topics Log` and never overwrite an article's existing topics.

With **Dry-run mode** enabled, a bulk run logs only and makes no backend calls or meta writes (the page shows a warning), and the success/skip counts are approximate.

## Troubleshooting

- **Toolkit URL not configured** (`backend_url_not_configured`, direct mode) in the log — set it in Settings.
- **Error codes via the gateway** (in the log, the metabox and the posts column):
  - `gateway_not_configured` — via the gateway is selected but the gateway URL or key is empty.
  - `gateway_UNAUTHORIZED` — the gateway key is wrong or revoked.
  - `gateway_TOOL_TIMEOUT` — the toolkit didn't answer the gateway in time.
  - `gateway_TOOL_ERROR_<n>` — the toolkit refused or failed, with status n.
  - `gateway_<status>` — the gateway or proxy answered without the gateway's error shape (e.g. `gateway_502` when the pod is down).
  - `gateway_http_request_failed` — no answer within 35 s, or the gateway is unreachable.
- **Topics never appear** — check the include/exclude tag rules; confirm Dry-run is off; check the log for `failure` events.
- **PHP errors on activation** — verify PHP version ≥ 7.4 and WordPress ≥ 5.0.
- **Article page broken after activation** — should never happen (see spec § Safety invariants). If it does, deactivate the plugin and open an issue with the PHP error log.
- **Bulk re-extract shows "Stopped after repeated errors"** — the backend was unreachable for several consecutive articles; check the active mode's URL (and key) and `Tools → AI4D Topics Log`, then click **Resume** to continue from where it stopped.

## License

Copyright © 2026 Konnektable Technologies Ltd.

Licensed under the European Union Public Licence v.1.2.
