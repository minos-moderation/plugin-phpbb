# Developing the phpBB extension

The administrator's manual is `README.md` (Polish). This page is for whoever changes the
code. The contract with the gateway is `docs/contract.md` of `minos-moderation/client-php`
(also installed at `vendor/minos-moderation/client-php/docs/contract.md`).

## Layout

The repository root is the extension root: phpBB loads it from `ext/minos/moderation/`.

| Path | What |
|---|---|
| `ext.php` | Refuses to be enabled without phpBB 3.3, PHP 7.4, cURL or the bundled client; before disabling and before deleting the data, stops the reports, withdraws everything and tells when that is not confirmed (R7). |
| `client_loader.php` | Loads `Minos\Client` from the bundled `vendor/` (see "Composer"). |
| `config/services.yml`, `config/routing.yml` | The services; the `POST /minos/webhook` route. |
| `event/webhook_access.php` | `POST` to `app.php/minos/webhook` only: past a disabled or overloaded board (`core.user_setup`). |
| `event/acp_notice.php`, `adm/style/event/` | Every ACP page: what is missing while the extension is switched on without a usable configuration; a disabling that was interrupted; a withdrawal of the consent nobody confirmed. |
| `event/listener.php` | Posting: holds a new post (`force_approved_state`) and sends it once it has an id; re-assesses an edit of a waiting post. MCP: marks held posts. Notifications: keeps phpBB's "in the queue" notice of a held post on the board only. |
| `service/submitter.php`, `service/curl_transport.php` | `POST /api/v1/b2b/oceny` and every class of answer. |
| `controller/webhook.php`, `service/receiver.php` | The receiving checklist: raw body, signature, payload, record. |
| `event/deferred_verdicts.php` | Applies what the webhook recorded, on `kernel.terminate`, after the answer. |
| `service/verdict_applier.php` | Verdict + settings → publish / publish masked / hold / soft-delete. |
| `service/pending_store.php` | The `minos_pending` table and its state machine. |
| `event/decisions.php` | A moderator's decision against a verdict the extension holds (`core.set_post_visibility_after`, `core.disapprove_posts_after`): R1. |
| `service/reporter.php`, `service/report_store.php` | A decision becomes a report in the durable queue (`minos_reports`), once; the withdrawal queue (`minos_withdrawals`); the record of the keys a text left under (`minos_relayed`): R2, R3, R5, R6. |
| `service/report_sender.php` | `POST /api/v1/b2b/zgloszenia` and `.../zgloszenia/wycofanie` and every class of answer: R3, R4, R6. |
| `service/settings.php` | The settings, read defensively (an unknown value never publishes). |
| `service/settings_reader.php` | The settings as the database holds them now, past phpBB's copy of the configuration: read before each report and each run of withdrawals (R3, R6, R7), and before the refusal of a key is recorded, cleared or acted on in the ACP. |
| `platform/forum.php` | Every phpBB operation on posts: the one class to check when phpBB changes. |
| `cron/sweeper.php` | Every 5 minutes: time-outs, retries, leftovers, pruning. |
| `acp/`, `controller/acp.php`, `adm/style/` | The ACP page. |
| `styles/all/template/event/` | The MCP note above a queued post. |
| `migrations/` | The table; the settings and the ACP module; the gateway's pause (`gateway_pause`, `shared_pause`); the user groups (`user_groups`); the time a verdict arrived (`verdict_times`); the moderators told once (`queue_notice`); the refused signatures (`signature_trace`); an earlier revision's `wsparcie` signalled once (`support_signal`); what a report needs of a verdict, the report and withdrawal queues and the consent setting, off (`report_queue`); the record of the relayed texts, filled from an installation of 0.2.0, and the mark of a disabling (`relayed_texts`); when a withdrawal's key was found gone, the mark that one ended unconfirmed, and when the gateway first refused the forum's key as unknown (`replaced_keys`). |
| `language/pl/`, `language/en/` | Polish texts, identical in both (see "Language"). |
| `bin/build-zip.sh`, `bin/package.php` | The installable package: the script installs the client from the lock, the packer decides what ships. |
| `bin/phpbb-text-fixtures.php`, `tests/fixtures/phpbb-3.3/` | What phpBB's real text formatter makes of a corpus (see "Text fixtures"); never shipped. |
| `bin/phpbb-checkout.sh` | phpBB 3.3.x at the one commit the stubs, the fixtures and the live board use. |
| `tests/functional/`, `phpunit.functional.xml.dist` | The extension on a live phpBB board (see "The live board"); never shipped, never run by `vendor/bin/phpunit`. |
| `.github/workflows/release.yml` | On a `v*` tag: builds the package, proves it with `.github/scripts/check-release-archive.sh` and attaches it to the GitHub Release. |

## The life of a post

A row of `minos_pending` moves `queued` → `pending` (the gateway said `202`) → `received`
(an outcome is recorded) → a final status: `published`, `masked`, `held`, `deleted`, or
`superseded` (a moderator acted first, or the post is gone). Every move is a conditional
`UPDATE` checked by its affected-row count, so a repeated delivery, a webhook that
overtakes its own `202`, and the cron task racing the webhook change a row once.

The time-out counts from the gateway's `202` (`mark_pending` moves `submitted_at` to it),
so the gateway always has its whole delivery window; a row the gateway never accepted counts
from its queueing. The digest of the text (`sent_md5`) is stored when the request is
prepared, before it leaves (`mark_sending`): a webhook that overtakes its own `202` is still
checked against the text sent. A row without a digest takes no verdict from the gateway
(nothing is recorded; it waits for its time-out or a new revision), and an outcome recorded
without one is applied to nothing.

`revision` counts edits while a post waits. The id sent is `phpbb:<post id>` for the first
revision and `phpbb:<post id>.<revision>` after an edit; a verdict for another revision is
answered `200` and dropped, save its `wsparcie` (see the A7 entry below).

The recorded outcome is applied in one database transaction together with the row's move
to its final status. The webhook applies it after its answer (`kernel.terminate`); if that
does not happen, the row stays `received` and the cron task applies it.

A row that timed out (`verdict = timeout`, final `published` or `held`) takes a verdict that
arrives late. A fail-open publication is marked on the row (`approved_at`, `approved_md5`);
a late verdict applies to the published post only while phpBB still shows the extension's
own approval (`post_delete_user = ANONYMOUS` and `post_delete_time = approved_at`: phpBB
records who changed a post's visibility and when) and the text it approved (the MD5). Any
other change - a moderator's deletion, restoration or approval, an edit made other than
through phpBB's posting form - supersedes it. An edit through the posting form, by the author
or a moderator, of a post that timed out (published by fail-open or held by fail-closed) is
reassessed instead: the post goes back to the queue (`ITEM_REAPPROVE` when it was published)
as a new revision, `phpbb:<id>.<n>` (`event/listener.php`, `pending_store::is_reopenable`);
a verdict for the text before the edit is not applied, but its `wsparcie` is (A7, below).
An edit of a post published on a verdict, or published unassessed after `nieocenione` or a
refusal, is not reassessed (the shared rule S6 is deferred until the gateway's capacity
decision).
"Back to the queue" is phpBB's `ITEM_REAPPROVE`, which the MCP queue lists.

## Decisions worth knowing

- **Fail-closed is the default** (as in the WordPress and MyBB plugins): an unassessed post
  waits for a human. An unrecognised stored value reads as fail-closed too.
- **Switched off, the extension does nothing**: the webhook answers `404` before reading
  anything, nothing is sent, and the cron task only forgets finished rows after 30 days and sends the withdrawals of consent still queued (R6, the exception F3 makes in 0.3.0)
  (`sweeper::sweep` prunes before it checks the switch; A8 holds whatever the switch, as in
  the WordPress and MyBB plugins, review C-3). Held posts wait for moderators.
  Switched on again in the ACP, every row still waiting (`queued`, `pending`) becomes a new
  revision, queued with a fresh time-out (`pending_store::restart_waiting`; the plugins'
  shared rule F9). The old revision's verdict, which the gateway may still deliver, is
  not applied, and its `wsparcie` files no report "after a decision": nobody decided, the
  same text goes again and brings its own (the restart marks the old revision's signal as
  claimed, `support_signalled`, when every revision before it is claimed already; after an
  edit whose earlier revision has not signalled yet, the claim stays, because it only moves
  forward and that revision's signal is real: a redundant report rather than a lost one;
  `AcpControllerTest`). Re-enabled in the extension manager with the setting left on, the cron
  task resumes where it stopped (overdue rows get the failure mode).
- **A disabled board still takes the gateway's deliveries** (review of #7, C-45). phpBB
  answers a guest on a disabled board (`board_disable`) or over its load limit (`limit_load`)
  with its own page and `200` before any route runs, which the gateway takes as delivered: the
  verdict would be lost. `event/webhook_access.php`, on `core.user_setup` (triggered before
  both checks), for a request that is all three - `app.php` as the script
  (`basename(getScriptName())` of phpBB's `symfony_request`), `/minos/webhook` as the path after
  it (`getPathInfo()`) and `POST` - defines `SKIP_CHECK_DISABLED` - phpBB's own way past the
  disabled board, as `ucp.php` and `memberlist.php` use it - and sets `limit_load` to `0` in
  memory for that request (phpBB itself sets `board_disable` in memory there). The verdict is
  applied as a moderator would apply it; readers see nothing until the board is enabled. No
  other script, route or method passes (`tests/Receiver/WebhookAccessTest.php`, each case in
  its own process; the live board's suite). The script is checked because the path is what
  follows the script's name: `viewtopic.php/minos/webhook` has the path `/minos/webhook` too,
  and before the check it showed a topic on a disabled board (review of #7, N1). `SCRIPT_NAME`
  is the script the server runs on PHP's built-in server, Apache (mod_php, FPM) and nginx
  with `fastcgi_split_path_info`; with URL rewriting (phpBB's `.htaccess`, its nginx sample)
  `/minos/webhook` reaches `app.php`, whose `SCRIPT_NAME` is `<board path>/app.php`. A server
  that leaves the path in `SCRIPT_NAME` gives a name other than `app.php`: the webhook then
  stays closed on a disabled board, never another script open. phpBB's other `app.php`,
  `install/app.php`, runs the installer's container, which loads no extension.
  phpBB's check for its `install/` directory (an update of phpBB in progress, `allow_install_dir`
  off) respects no constant, and the receiver should not work on tables that are being changed: the
  same listener sets the answer's status to `503` before it, so phpBB's page asks the gateway to
  deliver again. Nothing sets the status later (`msg_handler()`, `page_header()`), and where the
  request is let through (`allow_install_dir`), the controller's `Response` sets its own.
- **Switched on without a usable configuration, the failure mode** (shared rule F8): with
  no key, no secret or no usable gateway address, new posts are held as usual and get the
  failure mode at once (`refused`, `not_configured`), without a request; every ACP page says
  what is missing (`event/acp_notice.php` on `core.adm_page_header`, rendered by
  `adm/style/event/acp_overall_header_body_before.html`), never a stored value. A fresh
  installation starts switched off. Finished rows - the original of a masked post, the
  verdict - are kept 30 days (A8), pruned by the cron task.
- **A post without text to assess is the failure mode** (the plugins' shared rule F7
  of client-php's `docs/plugin-behaviour.md`): every post the settings cover is held
  (`listener::should_hold` no longer looks at the text), and one whose text sent would be
  empty gets the failure mode at once, without a request; the MCP notes "brak tekstu do
  oceny" (`error_code` `empty_text`). Empty means nothing a reader reads: only an image
  (`IMG`, also `[img=WxH]`, which phpBB stores as an `IMG`), an inline attachment
  (`ATTACHMENT`), a video (`FLASH`), a link with a blank label (`<URL>` whose text is blank),
  formatting around nothing, or a title alone (a new topic, a reply's own subject). Characters
  a reader does not see count as nothing (`forum::is_blank` with `forum::INVISIBLE`, the
  set of the WordPress and MyBB plugins: white space, `\p{Z}`, the format characters `\p{Cf}`
  - U+200B, U+00AD, U+2060, U+200E, ... -, the controls `\p{Cc}`, a mark without its base
  letter `\p{M}` - U+034F, U+FE0F -, the Hangul fillers U+115F, U+1160, U+3164, U+FFA0 and the
  blank Braille pattern U+2800), in the text, beside an image, in a link's label and in a
  poll; a letter keeps its combining marks and is text ("e" + U+0301). A text the pattern
  cannot read (not UTF-8) is kept and sent: more text, never less. The entity `&#8203;` typed as text stays visible text. Before
  F7 such a reply without a link or a title of its own was published unassessed, and an
  image went to the gateway as its address. A title is never sent alone; an address a reader
  sees (a bare one, `[url]X[/url]`) is text and is sent.
- **Staff and phpBB's own queue are skipped.** Posts by administrators and the forum's
  moderators are not held. A post phpBB queues anyway (no `f_noapprove`; by phpBB's
  defaults the newly registered users, see "phpBB APIs") is left to the moderators and not
  sent: nothing would be done with its verdict. The advisory mode for that queue (send such
  posts, let the verdict only annotate them) is the deferred shared rule S7, not done.
- **The administrator chooses whose posts are assessed: user groups** (audit K-53). A post
  is held only when its author belongs to one of the groups chosen in the ACP
  (`settings::group_ids`, a JSON list in `config_text`); none chosen means every group, the
  default and the behaviour before the setting. A damaged value, and a list whose groups all
  were deleted since, read as every group: the assessment is never switched off unseen. The
  author of a new post is the current user (`submit_post()` takes `$user->data['user_id']`
  for every mode but `edit`); `forum::in_groups` reads phpBB's `user_group` table, counting
  approved memberships only (`user_pending = 0`). The check runs after the staff and
  `f_noapprove` checks, so it costs one query for an assessable post only. An edit of a
  post the extension already holds is reassessed whatever the groups. A member may leave an
  open group (`GROUP_OPEN`, `GROUP_FREE`) by himself in the UCP (`ucp_groups` refuses
  "resign" for any other type) and post unassessed from then on: the ACP explains it and
  marks such groups in the list (`MINOS_GROUP_OPEN`).
- **The title is assessed with the text** (the shared rule of the Minos plugins): the first
  post of a topic is sent as the topic's title, decoded as a reader sees it, a blank line and
  the post's text, all within the 3000 characters; a reply as its own subject and its text,
  only when the author changed phpBB's default "Re: <title>". A title alone is never sent:
  a post that carries a title (every new topic; a reply with a subject of its own, read
  from `post_data['post_subject']` and `data['topic_title']` of
  `core.posting_modify_submit_post_before`) but has no text to assess, such as `[b] [/b]`,
  is held and gets the failure mode at once, as one with only a link does.
  Each attempt reads the title from the topic, and `sent_md5` covers it, so a title changed
  while the post waits is a new revision (an edit) or a verdict that no longer applies. A
  masked text that touches the title (or the blank line) holds the post: the extension never
  changes a title (`forum::masked_body`).
- **A poll is assessed with the post that carries it** (shared rule S5: a poll's question
  and options are part of the text of the post that carries the poll). In phpBB the poll is
  the topic's and is created and edited with its first post: that post's text sent is the
  title, a blank line, the question and each option on a line of its own, a blank line and
  the post's text (`forum::poll_of`, read on every attempt, so `sent_md5` covers it). A poll
  changed with the first post while it waits is an edit, hence a new revision; a poll
  changed otherwise makes a verdict for the old one stand aside (superseded). A mask that
  touches the poll holds the post, as one in the title does; with a poll, a post whose own
  text is blank is still sent (the poll is text to assess).
- **The text sent is read from phpBB's stored XML** (`forum::plain_text`), not with phpBB's
  `clean_formatting()`, which puts a space where every tag sat: `zak[b]a[/b]zane` would reach
  the gateway as "zak a zane" (recorded in `tests/fixtures/phpbb-3.3/`). Inline formatting adds
  nothing between words; `QUOTE`, `LIST`, `LI`, `CODE`, `br` and `p` start and end a line (one
  line break, or the author's own); `<s>`/`<e>` (the typed markup) are dropped; `IMG`,
  `ATTACHMENT` and `FLASH` add no text (`forum::MEDIA_ELEMENTS`: their content is an address
  or a file name the reader does not read), and the `title`/`alt` attributes collected are
  added only beside other text, never alone (F7). A stored text
  that is not XML (phpBB 3.0's storage) is read with its markup, hiding nothing: a whole
  reading with markup to spare, not a failed one. A text phpBB itself takes for its XML
  (`forum::XML_MARK`, `#^<[rt][ >]#`, the test of `generate_text_for_display()`) that does
  not parse is a failed extraction (F7, 2026-11-05): `plain_text` gives null, `text_of`
  too (also for a poll's question or option), and the post gets the failure mode at once
  with `error_code` `unreadable_text` ("nie udało się odczytać tekstu postu" in the MCP),
  nothing sent - not the title, not the part that parsed. Before, it was read as phpBB
  3.0's storage, its tags stripped, and sent (`ListenerTest`, `RealFormatterFixtureTest`). The XML
  parser is PHP's DOM, which phpBB 3.3 itself requires (its text formatter does).
- **A refusal that outlasts the wait is the failure mode at once** (the plugins' shared rule
  F5c): when `ponow_za_s`, taken as sent (not shortened to the retry cap), ends after a
  row's time-out, the row gets the failure mode (`timeout`, with the refusal's code) instead
  of a retry no verdict could follow.
- **One refused request, not one per post: the shared pause of sending** (audit K-39). Every
  `429` (the key's daily limit, its minute or in-flight limit, the shared ceiling, a full
  queue, any other code), every `503`, a `408` (counted as no answer), no answer at all and
  a `2xx` other than `202` (kind `foreign`: something else answered at the gateway's
  address; the ACP says to check it) start the gateway's pause
  (`settings::record_pause`: the kind, the code and until when - `ponow_za_s`, capped at a
  day, or 60 s without it - in three `config` values from the `gateway_pause` and
  `shared_pause` migrations). While it lasts `submitter::submit` sends nothing: a post from an
  author's request stays `queued` for the cron task, and a run of the cron task stops before
  its next batch (`hold_back`). A row whose time-out comes before the pause ends gets the
  failure mode at once, with the pause's code (F5c). Each refusal by the key's limits spends
  its allowance (the contract: only a refusal the key did not cause is free), hence the pause.
  A `500`, `502` or `504` is retried per row and pauses nothing.
- **Only `202` accepts** (the plugins' shared rule `F5a` of client-php's `docs/plugin-behaviour.md`): a `202` accepts
  each item its `przyjete` names, and an item it leaves out is retried (`bad_answer`, the
  backoff) while the others wait for their webhooks; any other `2xx`, also one naming every
  item, is retried with the backoff and pauses the sending as a `503` does (`http_<status>`),
  never a configuration error; a `408` is a network failure (retried, a pause), not a
  configuration error. `tests/EndToEnd` proves it over HTTP: a 200 naming the post, then a
  408, at the gateway's address, then the mock's 202 and its verdict. The ACP shows the pause with its kind and hour, never the key or a
  body; the next `202` forgets it, and so does every save of the ACP form
  (`settings::save`): a new key or gateway address is tried at once, and a pause that still
  holds comes back after that one refused request.
- **The time to a verdict is measured on the forum** (audit K-36). `received_at` (migration
  `verdict_times`) is when the gateway's outcome arrived (`record_verdict`, from the
  receiver's `$now`; the extension's own outcomes keep 0); `submitted_at` is the `202`. The
  ACP shows, for the last 7 days, the median and P95 of their difference by nearest rank
  (`pending_store::verdict_stats`: two counts and two one-row `ORDER BY ... LIMIT` queries,
  measured only where `received_at >= submitted_at`, so the unsigned subtraction never goes
  negative), the counts of the four verdicts and of the time-outs handled since. A late
  verdict for a timed-out row counts with its true wait; an edit (a new revision) resets
  `received_at`. Times and counts only; no request to the gateway.
- **Only a whole text is published on the gateway's word.** The gateway sees the first 3000
  characters; for a longer post `bezpieczne` is the failure mode, `ocenzurowane` holds,
  `zablokowane` still blocks. The row's `truncated` flag drives the notes in the MCP and ACP.
- **A masked text is published only if it fits and once it is stored.** It must be the text
  sent with characters replaced by `█` (same length in characters), and the text sent must
  equal the post's unparsed text (no BBCode, quote or attribute text transformed), else the
  post is held (`mask_manual`, the masked text shown to moderators). The update is checked
  and the text read back; otherwise everything rolls back and the post is held
  (`mask_failed`).
- **`wsparcie`: an active signal in the moderators' queue, never a removal** (the plugins'
  shared rule A7 of client-php's `docs/plugin-behaviour.md`: never deleted, rejected or
  hidden automatically; it stays held, or stays published, until a person decides). The
  moderator log has `LOG_MINOS_SUPPORT` beside every decision; nothing goes to the author.
  A new post: `verdict_applier::decide` takes the row's `support`, and `zablokowane` with
  `wsparcie` is `HOLD` whatever the "zablokowane" setting: the post stays in the MCP approval
  queue (marked "potrzebne wsparcie", with the note above its text) and the moderators get the
  queue e-mail once (`notify_queue`, as for every hold). A published post is not in that
  queue, so it is reported: whenever the outcome leaves the post published (`published`,
  `masked`), `forum::report_support` files a report in the MCP's "Reported posts" through
  phpBB's own report handler (`phpbb.report.handler_factory` → `add_report()`; reason
  "other", which phpBB never lets an administrator delete; the text
  `MINOS_SUPPORT_REPORT[_LATE]` names the verdict, never the post's text), and phpBB notifies
  the moderators as for any report (`notification.type.report_post`). A late verdict that
  would take back a post the failure mode published (`zablokowane` under either setting,
  `ocenzurowane` held, with a mask that does not fit, or with a mask that cannot be stored -
  `mask_failed`, where the original stays published as the failure mode published it) leaves
  it published instead (`LEAVE_PUBLISHED`, `LOG_MINOS_POST_LEFT_PUBLISHED`) and reports it; a
  late mask that fits is applied (`masked`) and reported too. The reporter is the
  guest: phpBB names the request's user, which is the guest in the webhook's request; in
  another request (the cron task in a member's page view, the CLI) the user's data is the
  guest's for the call and restored after it, with the permissions phpBB reloads for the
  report. In phpBB's CLI (`bin/phpbbcli.php cron:run`) the user's data has no
  `user_permissions` (phpBB sets only `user_id`), so there is nothing to reload: after a
  report, `$auth` holds the guest's permissions (loaded by `add_report()`) until the end of
  the run, where it held none before. Harmless today: the extension asks `$auth` nothing in
  a cron run; another task later in the same run would see a guest's rights, what any
  visitor has. phpBB checks the reporter's `f_list`, `f_read` and `f_report` (a guest has no
  `f_report` by default): the listener on `core.report_post_auth` clears that check for the
  extension's own report only (`forum::reporting()`). A post with an open report (phpBB
  refuses a second: `already_reported_exception`) is not reported again, and a repeated
  delivery is dropped before it (the row is no longer `received`). Any other refusal (the
  post gone, a check another extension adds on `core.report_post_auth` after this one) leaves
  the post published and writes `LOG_MINOS_SUPPORT_REPORT_FAILED` into the error log: the
  post's id and phpBB's code (a language key, else the exception's class), never its text;
  so does a board that lacks the reason "other" or the guest's account (codes
  `NO_REASON_OTHER`, `NO_GUEST_USER`; before, that report failed without a trace). The report keeps phpBB's
  copy of the post as reported, as every report does, under the forum's rules (A8).
  **The signal comes also after a person decided** (A7's "whatever the verdict"; the owner's
  decision of 2026-11-01: the person's decision is about the post's visibility, not about
  the signal). A verdict with `wsparcie` that arrives after a moderator approved, soft-deleted
  or otherwise changed the post (the row becomes `superseded`), or for the text before an
  edit through phpBB's posting form (a verdict for an earlier revision, which the receiver
  does not record), applies nothing of the verdict: the post stays as the person left it,
  published, deleted or back in the queue for its new text. It writes `LOG_MINOS_SUPPORT` and
  files the report, whose text (`MINOS_SUPPORT_REPORT_AFTER_DECISION`) says the verdict came
  after a moderator's decision or an edit and is about the text before it. Once per verdict:
  a superseded row is no longer `received`, and an earlier revision's signal is claimed
  (`pending_store::claim_earlier_support`, the `support_signalled` column of migration
  `support_signal`: that revision + 1) in one transaction with the report, before the
  webhook's answer, so a failure rolls both back and the gateway's next delivery tries again.
  The claim moves forward only, by decision: a verdict for an older revision that arrives
  after a newer revision's signal adds no second one (the moderators have the post in their
  reports for a text before an edit already, and phpBB keeps one open report per post);
  a newer revision's after an older one's is raised (`SupportAfterDecisionTest`).
  An edit that overtakes a verdict already recorded but not yet applied (the row
  `received`: the webhook applies after its answer, the cron task after a stop) drops that
  verdict as well, and its `wsparcie` is raised at once, in the editing request, as for a
  verdict that arrives after the edit (`pending_store::restart` names the old revision and
  verdict, restarting such a row only by an update that names both; `listener` raises it
  through `verdict_applier::signal_earlier_support`). The gateway does not deliver that
  verdict again, so a failure there is never thrown into the author's posting: the claim and
  the report roll back and the error log gets `LOG_MINOS_SUPPORT_LOST` with the post's id.
  A post that is gone (phpBB's "disapprove" deletes a queued post) cannot be reported: the
  error log gets `LOG_MINOS_SUPPORT_POST_GONE` with its id.
- **Soft-deleting an unapproved post approves it first.** `content_visibility` accounts an
  unapproved -> deleted change as if the post had been counted, lowering `user_posts` and
  `num_posts`; approve-then-delete inside one transaction keeps the counters right.
- **Notifications once.** `content_visibility` sends none; the extension's approval sends
  what the MCP's approval would (topic, or post and bookmark; quote), and the adapter never
  approves a post that is not in the queue, so phpBB's own path is never doubled.
- **The moderators' e-mail about a post in the queue waits for the outcome** (audit K-60).
  `submit_post()` notifies the moderators of every post it stores in the queue
  (`topic_in_queue` / `post_in_queue`, also by e-mail). For a post the extension holds - its
  flag is in the post data, which `submit_post()` merges into the notification's data - the
  listener on `core.notification_manager_add_notifications` keeps only the board method of
  every recipient: the notice is listed, no e-mail leaves. When the extension leaves the post
  to a moderator (`HELD`: a verdict, the fail-closed failure mode, no text to assess, or an
  outcome that no longer fits the post), `forum::notify_queue` withdraws the notice and adds
  it again, so phpBB - which skips a user already notified about the item by any method -
  sends it by every method once. Once per post: the row's `announced` mark (migration
  `queue_notice`, kept by every new revision) is claimed first (`mark_announced`), because a
  second withdraw-and-add would remove the board notice of a moderator whom phpBB then skips
  for the e-mail it remembers; a later hold (a late verdict, an edit, the assessment switched
  off again) leaves the first notice listed and sends no second e-mail. A post the extension publishes withdraws the notice
  (`approve()`) and never e-mails. A post the extension does not hold keeps phpBB's own
  notification. Switched off in the ACP while posts wait, every post still in the queue gets
  its e-mail then (`controller/acp.php`, at most 1000); disabled in the extension manager,
  nothing runs: the notices stay listed and no e-mail follows.
- **The key and the secret** live in `config_text`, are read raw from the ACP form (phpBB's
  `request->variable()` would HTML-escape a secret), and are shown back only as a prefix. A
  stored secret that is not 16-255 visible characters refuses every delivery.
- **A refused signature leaves a trace for the ACP** (audit K-60): the receiver checks with
  the client's `Signature::check` (0.2.0; `verify` with the reason, so the verification is
  still the client's) and counts each refusal in one dynamic `config` value (migration
  `signature_trace`; dynamic, so an unauthenticated request never empties phpBB's config
  cache): how many since a delivery last passed, and the reason and moment of the last -
  `malformed`, `stale` (more than 300 s from the forum's clock) or `mismatch` (another secret
  or another body). Never the header, the body or the secret. The answer stays `401` with an
  empty body whatever the reason. A delivery that passes, and a new secret saved in the ACP,
  forget it. Anyone who knows the webhook URL can add to it, which the ACP says.
- **The last refusal lasts as long as its cause** (`settings::record_error`: the status, the code
  and the route). An answer that accepts ends one of the same route, and any `401`, which was about
  the key (`settings::accepted`, from `submitter` and `report_sender`); saving the settings ends it
  with another key, gateway or profile, and always one that was not about the posts, which are not
  sent again anyway. While one about the posts stands (`settings::refused`), the settings page does
  not say that the extension works.
- **`link_domains`** approximates registrable domains without the Public Suffix List: two
  labels, three under a country code's `co`/`com`/`net`/`org`/`edu`/`gov`/`ac`/`info`/`biz`.
- **A medium's address is not a link** (the plugins' shared rules S2 and F7). phpBB 3.3
  links the address inside `[img]` and `[flash]` itself: the stored XML holds an `<URL>`
  inside the `IMG` or `FLASH` element (`tests/fixtures/phpbb-3.3/image*.json`, `flash*.json`).
  `forum::links_of` reads the stored XML with PHP's DOM and counts only `<URL>` elements with
  no ancestor in `forum::MEDIA_ELEMENTS`: `meta.links` and `meta.link_domains` leave out an
  image's or a video's address (before, both were counted and the domain sent). A linked image
  (`[url=X][img]Y[/img][/url]`, an `IMG` inside a `URL`) is a link to X. A stored text that is
  not XML (phpBB 3.0's storage) has every `<URL` counted, as before: more signals, never
  fewer.
- **`language/en/` holds the Polish texts.** phpBB falls back to `en` when the user's
  language has no file of the extension; the extension speaks Polish, and identical files
  mean nobody sees raw keys. `tests/Repo/LanguageTest.php` keeps them identical.

## Reports of wrong verdicts and the consent (R1-R7)

The rules are client-php's 0.3.0 (`docs/plugin-behaviour.md`, "Reporting a wrong
verdict, and withdrawing consent"); this is how phpBB carries them out.

- **What a moderator decided is read where phpBB changes visibility.** Every approval,
  restoration and soft deletion - the MCP queue (`mcp_queue::approve_posts()`, topics too), the
  posting form's and the MCP's soft delete, the restoration of a post or topic - goes through
  `content_visibility::set_post_visibility()`, which triggers `core.set_post_visibility_after`
  with the acting `user_id`. `event/decisions.php` listens there: the extension's own changes
  (`forum::set_visibility`) carry `ANONYMOUS`, so its failure mode and its late verdicts are never
  mistaken for a moderator's; the acting user must be the request's user and hold `m_approve`
  (to make visible) or `m_softdelete`/`m_delete` (to hide) on the forum, and must not be the
  post's author (an author's own deletion is no moderation decision). A disapproval deletes the
  post (`core.disapprove_posts_after`, `post_info`): it is a decision to `zablokowane` for a held
  `ocenzurowane` verdict. What phpBB's events cannot tell: why a moderator soft-deleted
  (spam in the topic, a rule unrelated to the verdict): every moderator's soft delete of a post the
  gateway let through is read as "hide", and the README says so.
- **The verdict is kept** to be reported later: `pending_store::record_verdict` stores the
  `wersja` and `mark_sending` the profile the post was assessed on (migration `report_queue`),
  next to the verdict, the categories and `sent_md5` the row already had. They live as long as the
  row (30 days after the post was settled, A8): a decision after that finds no verdict and is no
  report. Only a row with a verdict of the gateway counts: `bezpieczne`, `ocenzurowane`,
  `zablokowane`, with a text sent; a `timeout`, `refused`, `nieocenione` or unsent row is not a
  verdict. The beginning of a longer post (`truncated`) is a verdict only as a block (S4a).
- **One report per decision.** `pending_store::set_decided` stores the label the moderator
  gave (`decided`) by a conditional `UPDATE`, in the transaction that queues the report
  (`reporter::decided`): the same label again - the event repeated - changes no row and queues
  nothing; going back to the gateway's own label is recorded but is no report (the gateway
  refuses it, `brak_roznicy`); deciding against it again is a new decision and a new report. A
  new revision (an edit) forgets the decision, with the verdict.
- **The consent** (`settings::consent`, `config` `minos_moderation_consent`) is off on a fresh
  install and on an upgrade (the migration adds it as `0`), and only the ACP form sets it. The
  text is stored in the queued report only when the consent is on and the post's text now is the
  text sent for the verdict (`md5` equals `sent_md5`, A1); the sender reads the consent AGAIN when
  it sends (R3), from the database: a report queued under a consent withdrawn since goes without
  text, and the stored text is dropped. A report that was counted loses its text at once.
- **Sending** is `cron/sweeper.php` through `service/report_sender.php`, in the order: forget
  (A8), withdrawals (whatever the switch, F3's exception), then reports (only switched on and
  able to submit). The request bodies are exactly the contract's tables. The gateway's answers
  are R4's; the shared pause of sending (`settings::record_pause`) is NOT started by a report's
  answer: the contract gives reports and withdrawals pools of their own (`limit_zgloszen_klucza`,
  `limit_wycofan_klucza`, which assessments never spend), so each report and withdrawal keeps its own
  `retry_at` (`ponow_za_s`, else 60 s doubling to 1 h) and a run stops after the first answer that
  asks to wait. Another request may change everything while a run waits for the gateway, and
  phpBB loads its configuration once per process (the plain settings from a cache file), so
  `send_report` first CLAIMS the row (`report_store::claim_report`: one conditional `UPDATE`,
  affected rows = 1; `text_sent` says whether it holds a text) and only then reads the row, the
  switch, the leaving mark, the key, the gateway and the consent (`settings_reader::read`). A
  consent withdrawn before the claim is seen; one withdrawn after it finds the text in flight and
  is sent after it. Switched off, being disabled, or another key or gateway than when the run's
  reports began: the row is given back and the run stops. Every later write names the claim's
  moment, so an answer never lands on a row that is gone or was taken by another run; the moment
  is the clock's, not the run's beginning. A report left `sending` by a request that never came back is sent again after
  `report_store::STALE_S`: counted twice is the safer error. The `Retry-After` header is not read
  (the body carries the same number).
- **A text counts as relayed from the moment before its request** (`mark_relayed`: a row of
  `minos_relayed` with the key's fingerprint). Only the gateway's own `4xx` (a code in its JSON:
  the contract checks a report before it relays the text) and an outcome that says so
  (`odrzucone`, `wylaczone`, `bez_tresci`) take that back; no answer, a `5xx`, a redirect, a
  proxy's page do not. The record holds one row per key (`merge_relayed`), outlives the report,
  and ends with a confirmed withdrawal of everything for the key, by row id (`covered_now`), so
  a text that left in the same second as the withdrawal is not forgotten.
- **Withdrawals** (`report_store::queue_withdrawal`) are rows, not flags: `all` when the ACP
  switches the consent off (for the current key and every other key on record), `id` for one item
  (`reporter::withdraw_one`; no ACP control calls it: R6's "when a person asks" has no page here
  yet). Queuing deletes the text any waiting report holds. Those of everything are sent first, and
  a confirmed one ends the key's earlier ones too. Each is claimed as a report is. The sender
  waits while a report that carries a text is in flight (`text_in_flight`); the run that sent a
  text sends the withdrawals once more at its end (`report_sender::text_left`), because the
  extension may be disabled by then; and when one was confirmed all the same while the text was on
  its way, the withdrawal of its id is queued again. A `200` confirms only with the contract's
  `wycofano: true`. A `4xx` other than `429` is logged, shown in the ACP and kept queued, tried
  hourly.
- **A key that is not the forum's any more** (replaced or cleared without the ACP form, or replaced
  after `brak_klucza`) has left, with the consent on too: the next run queues `wszystkie` for every
  such key on record (`report_store::withdraw_replaced`; the waiting texts of a standing consent
  stay) and dates each of its open withdrawals (`mark_replaced`, `key_gone_at`, migration
  `replaced_keys`; 0 again when the key is back, and the withdrawal goes under it). It ends
  unconfirmed `END_S` (30 days) after that, whatever the gateway answered before
  (`end_replaced`): all of the key's open withdrawals together, and with them the record of its
  texts, so the end is told once. Under the forum's own key a withdrawal
  ends only on a `brak_klucza` received 30 days or more after the first one (`end_refused`, from
  `send_withdrawals` alone: disabling never ends one). What the migration `relayed_texts` reopens
  for a key that was replaced before the update ends in the same way, dated by the first run.
- **A withdrawal nobody confirmed is told** without anyone looking for it: the error log
  (`LOG_MINOS_WITHDRAWAL_UNCONFIRMED` once per reason, `LOG_MINOS_WITHDRAWALS_WAITING` once per key
  found gone, `LOG_MINOS_WITHDRAWALS_DROPPED` at an unconfirmed end) and every ACP page
  (`acp_notice::withdrawal_messages`). The end stays there (`settings::WITHDRAWAL_ENDED`) until the
  settings are saved from a page that told of it. `withdrawal_troubles` never raises an SQL error:
  with files newer than the tables the administrator still needs the extension manager.
- **A consent that goes off without the ACP form** (`config:set`, a restored backup) is taken
  back by the next run, whatever the switch (`report_sender::prepare_withdrawals`): the waiting
  texts are deleted and every key on record without an open withdrawal of everything gets one.
- **A key withdraws only its own reports.** The record of a relayed text holds the SHA-256
  fingerprint of the key it went under (`key_fp`, `settings::key_fingerprint()`; never the key),
  and so does every withdrawal queued. `report_sender::send_withdrawals` sends a withdrawal only
  under the key it was queued for (another key leaves it open and the ACP says so; such a row is not even selected by
  `due_withdrawals`, so it never fills the batch); the ACP
  refuses to replace a key while `report_store::texts_relayed_under()` holds - a text left under
  it (`minos_relayed`) after its last confirmed `wszystkie` - unless the gateway said that it does
  not know the key: `401` with its own JSON code `brak_klucza`, to a post, a report or a withdrawal.
  The FIRST such answer is kept apart from the last refusal the ACP shows (`settings::KEY_REFUSED`: the
  key's fingerprint, the time and the SHA-256 of the gateway's address that said it), so the
  release lasts whatever is answered, sent or saved since
  (`ReviewFixesTest::testARevokedKeyCanBeReplacedWhateverFollowsItsFirstRefusal`). Only this ends
  it: the gateway accepts something under the key (`settings::key_accepted`: a `202` that names an
  item, a report's `200` with its `przekazanie`, a confirmed withdrawal;
  `testAnythingTheGatewayAcceptsUnderTheKeyEndsTheRelease`), another key is saved, or a run finds
  that the forum has another key (`forget_refusal_of_another_key`, from `follow_replaced_keys`): a
  key set back in the database is then to be refused anew; one changed and set back between two runs
  is not noticed. The refusal holds at its own address only (`key_unknown_since` with the address of
  the form): under another one the key may be known, so a form that changes both is refused until
  the address is saved and the gateway there refuses the key. One recorded by an earlier version, or
  carried over by the migration, names no address and holds for any. The record is read from the
  database (`settings_reader`) when the form is saved, and before it is written or cleared, and
  changed only if it is still the one read (`config::set_atomic`), because a cron run under way
  has the configuration of its beginning: it neither misses a refusal recorded since nor clears
  the one of a newer key (`KeyReleaseTest`).
  Nothing else releases the lock - not a `403` (`nie_ta_powierzchnia`), not a
  `401` that is not the gateway's (HTML, a proxy, another code): fail closed. What the old key relayed, also after that first
  refusal, is then protected by its record and its withdrawal, which goes on to its own end
  (`testATextSentAfterTheRefusalKeepsItsOwnWithdrawal`,
  `testTheFirstRefusalSurvivesAnyAnswerBetweenTwoRefusals`: a withdrawal's `refused_at` is set once,
  and `end_refused` counts from it). The migration `replaced_keys` carries over a refusal the forum's
  key has at the update. The row stays visible (`MINOS_WITHDRAWAL_KEY_REVOKED` names
  the gateway's operator; `MINOS_WITHDRAWAL_OTHER_KEY` asks for the previous key). So the sequence is: consent
  off, the gateway confirms, then the new key. The consent is switched off only after its
  withdrawal is queued (`withdraw_everything` is one transaction with the deletion of the waiting
  texts). An open withdrawal of a key that was replaced or cleared, with no text on record under
  it, covers nothing and is dropped at once with a count in the error log (`drop_void`,
  `LOG_MINOS_WITHDRAWALS_VOID`).
- **A topic soft-deleted whole** (`core.set_post_visibility_after` with no post ids and
  `ITEM_DELETED`) is reported only when exactly one post changed (`forum::posts_changed_by`):
  phpBB hides the only post of a topic this way, and that is the decision about that post. A
  topic of several posts would be one counted report per post for one decision (R1, R5): none.
  A topic made visible whole, and a single post hidden, are reported.
- **Leaving** (R7): `ext::disable_step()` and `ext::purge_step()`, with phpBB's own services
  (`config`, `config_text`, `dbal.conn`, `dbal.tools`, `log`, `template`, `language`: the
  extension's are not in the container while it is disabled).
  - *The reports stop first.* phpBB counts the extension as enabled until `disable_step` returns
    and has no switch for the cron task of an enabled extension, so the job cannot be taken off:
    `settings::LEAVING` (dynamic, so never from the config cache) is written before the withdrawal
    is queued, and `send_report` reads it after each claim. `enable_step` clears it.
  - *Then everything is withdrawn* (`report_sender::withdraw_now`): one request of 10 s, for the
    newest `wszystkie` of the current key, due or not, before any single one. While a text is in
    flight a confirmation does not cover it: the withdrawal stays open and due at any moment
    (`retry_at` 0, because the run that sent the text compares by its own clock), it is asked for
    once more when the text was answered meanwhile, and otherwise by the run that sent the text.
    `disable_step` asks only when the consent is on or something is on record or open;
    `purge_step` whenever a key is set, also without the tables
    (`withdraw_unrecorded`). Its state between steps is `WITHDRAWN` or `LEFT`; any other state,
    also the `true` of an interrupted enabling, is the first step.
  - *What is not confirmed is told*, and blocks nothing: phpBB's error log, under phpBB's own
    `LOG_GENERAL_ERROR` (the extension's language files are not loaded any more); the extension
    manager's last message, by the template variable `L_EXTENSION_DISABLE_SUCCESS` or
    `L_EXTENSION_DELETE_DATA_SUCCESS`, which phpBB's `lang()` template function prefers to the
    language string; and stderr in `phpbbcli.php`. phpBB runs every step of a deletion in one
    request, yet past half of `max_execution_time` (at once where it is 0) also tells the browser
    to come back for the next one: the last step takes that back (`S_NEXT_STEP`, `META`), or the
    message would be gone before anyone read it.
  - *"Delete data" while a cron run waits for a text's answer:* the run finds the tables gone
    (`report_store::exists`; an SQL error would end phpBB's request) and asks for `wszystkie`
    itself.
  - *An interrupted disabling* (the request died between the mark and phpBB's own state) leaves the
    extension enabled with its reports held back: `acp_notice` says so on every ACP page once the
    mark is 120 s old; disabling again or saving the settings ends it.
  - *Files replaced without disabling first*, so with the tables of 0.2.0: `ext` looks at which
    tables exist and works without the record, asking always.
- **Updating from 0.2.0** (`migrations/relayed_texts.php`): the record is filled from the reports
  that carried a text, except those whose one request the gateway itself refused or whose text was
  not taken (0.2.0 counted them and locked the key), and from the open withdrawals, whose reports
  may be forgotten; a key a confirmed withdrawal covers gets none. 0.2.0 dated a text by the
  beginning of its cron run, so a withdrawal covers it only when queued an hour (`RUN_S`, phpBB's
  cron lock) after that, unless the text was counted at its first request. Running the migration
  again changes nothing. A known limit: a text that 0.2.0 relayed more than 30 days before the
  update has no report left to be seen by. In the documented order (disable, replace the files,
  enable) it needs none: disabling 0.2.0 withdraws it, or leaves an open withdrawal, which is
  recorded. With the files replaced first, disabling withdraws it too. Without either it stays
  unrecorded: the key field is not locked, an open withdrawal of its key ends when the key is
  replaced, and a consent switched off in the database alone is not withdrawn; switching it off
  on the settings page, disabling and "Delete data" still withdraw it under its key.
  Another: with the key already replaced, a text not taken at its first request and a withdrawal
  confirmed less than an hour after that run, the old key's withdrawal is opened again; it is
  told, and ends when the old key is set back, or 30 days after the first run that found it gone.

## The shared rules

The rules every Minos plugin shares are client-php's `docs/plugin-behaviour.md`; the
entries above say how this extension carries them out. This table maps every identifier (D1)
to the code and the tests that implement it, to an `odstępstwo` with the issue that closes
it, or to an optional rule left out. It follows the rules as client-php's tag `v0.3.0`
states them, F10, F11, R1-R7 and the 2026-11-05 wording (F7, S1, S2, S3, A7, D1) included; the
lock is at that tag. The rows marked "0.3.0" (`F11`, `R1`-`R7`) are the rules that tag added
(minos-moderation/client-php#21 and #23).

| Id | In short | phpBB: mechanism, or deviation |
|---|---|---|
| `F1` | fail-closed by default | `settings::fail_mode` (`fail-closed` the default; any unknown stored value reads as fail-closed); `ExtensionTest::testANewInstallationStartsOffWithTheDocumentedDefaults`, `testAnUnrecognisedStoredValueNeverPublishesByItself`, `WebhookTest::testUnassessedFollowsTheFailureMode` |
| `F2` | a time-out of at least 20 minutes | `settings::timeout_seconds` (20 to 1440 minutes, a lower stored value reads as 20), counted from the `202`; `ExtensionTest::testTheTimeoutIsNeverUnderTwentyMinutes`, `SweeperTest::testTheWaitForAVerdictCountsFromTheGatewaysAcceptance` |
| `F3` | switched off: 404, and nothing happens | `receiver::receive` (404 before reading anything), `listener` (nothing held or sent), `sweeper::sweep` (no apply, time-out, retry or report; only the 30-day pruning of A8, which holds whatever the switch, and, as 0.3.0's F3 excepts, the withdrawals of R6); `WebhookTest::testSwitchedOffTheWebhookAnswers404AndRecordsNothing`, `ListenerTest::testSwitchedOffAnEditOfAWaitingPostIsNotSent`, `SweeperTest::testSwitchedOffTheTaskOnlyForgetsAndHeldPostsWaitForAModerator` |
| `F4` | 401 without a usable secret | `settings::valid_secret` (16-255 visible ASCII characters) before `Signature::check` in `receiver::receive`; `WebhookTest::testWithoutAUsableStoredSecretEveryDeliveryIsRefused` |
| `F5a` | retry 429, 5xx, 408, network failures and a 2xx that accepts nothing; only `202` accepts | `submitter` ("Only `202` accepts" and the shared pause above); `SubmitterTest::testOnlyA202AcceptsAnyOther2xxIsRetriedWithAPause`, `testA408IsANetworkFailureRetriedWithAPause`, `testA202AcceptsTheItemsItNamesAndTheRestIsRetried`, `MockGatewayTest::testOnlyTheMocksAcceptanceAcceptsAPostOverHttp` |
| `F5b` | any other 4xx is a configuration error | `submitter` (the failure mode, the error log with the code only); `SubmitterTest::testAConfigurationRefusalAppliesTheFailureModeAndRecordsOnlyTheCode`, `testARedirectIsAConfigurationError`; told until its cause is gone: `AcpControllerTest::testARefusalHoldsBackTheGreenStatusUntilItsCauseIsGone`, `testSavingForgetsARefusalOnlyWithWhatMayHaveCausedIt`, `testARefusalEndsWithAnAcceptanceThatIsAboutTheSameThing` |
| `F5c` | a `ponow_za_s` past the time-out: the failure mode at once | `submitter` (`ponow_za_s` as sent, before the retry cap; also a pause that outlasts a row's wait); `SubmitterTest::testARefusalEndingAfterThePostsTimeoutAppliesTheFailureModeAtOnce`, `testAPostWhoseWaitEndsBeforeThePauseGetsTheFailureModeAtOnceUnsent` |
| `F5d` | optional: re-send what fail-open published unassessed once the limit renews | not implemented: the rule is optional and off by default (nie wdrożono, reguła opcjonalna); not a deviation |
| `F6` | a failing row never stops a loop | `sweeper::sweep`, `deferred_verdicts`, `submitter::submit` (a `try` per row, `forum::log_failure` with the step and the post id); `FailureIsolationTest` |
| `F7` | no text to assess, or a failed extraction: the failure mode; a bare URL the reader sees, and visible punctuation, are text | `forum::plain_text`, `text_of` (`MEDIA_ELEMENTS`, `INVISIBLE`, a title never alone; phpBB's XML that does not parse is `unreadable_text`), `submitter::prepare` (`empty_text`); `ListenerTest::testAPostWithoutTextAReaderReadsGoesToTheFailureModeUnsent`, `testATitleOverAnImageAndAnInvisibleCharacterIsNeverSentAlone`, `testAnAddressAReaderSeesIsTextAndIsSentWithItsLink`, `testPhpbbsXmlThatDoesNotParseIsAFailedExtractionAndNothingIsSent`, `testAPollOptionThatDoesNotParseSendsNotEvenTheTextThatDoes`. An image's address: `forum::MEDIA_ELEMENTS` add no text (`plain_text`) and no link (`links_of`), see S2 |
| `F8` | switched on without a usable configuration: the failure mode; a fresh install is off | `settings::is_ready`, `submitter` (`not_configured` at once, no request), `event/acp_notice.php`; `ListenerTest::testSwitchedOnWithoutAUsableConfigurationANewPostGetsTheFailureModeAtOnce`, `AcpNoticeTest::testSwitchedOnWithoutAUsableConfigurationEveryAcpPageSaysWhy`, `ExtensionTest::testANewInstallationStartsOffWithTheDocumentedDefaults` |
| `F9` | switched on again: what waited is re-sent with a fresh time-out | `controller\acp` → `pending_store::restart_waiting` (a new revision, the old revision's signal claimed); `AcpControllerTest::testSwitchingOnAgainSendsWhatWaitedWithAFreshTimeout`, `testTheOldRevisionsVerdictAfterSwitchingOnAgainFilesNoReportAboutADecision` |
| `F10` | the receiver answers `2xx` only for a stored verdict; a platform page in its place must be a non-`2xx` | during an update of phpBB (its `install/` directory present, `allow_install_dir` off) `user::setup()` answers every request with phpBB's "board disabled" page: `event/webhook_access.php` gives it `503` for a delivery (`WebhookAccessTest::testDuringAnUpdateOfPhpbbADeliveryIsToBeSentAgain`, the live board's `test_a_delivery_during_an_update_of_phpbb_is_to_be_sent_again`); an update longer than the gateway's TTL is a time-out, which the README tells. Otherwise: `service\receiver::receive` records the verdict (`pending_store::record_verdict`, the row `received`) before the controller answers `200`, and applies it after the answer, or from the cron task (`Cron\FailureIsolationTest::testALeftoverVerdictThatFailsLeavesTheOthersToBeApplied`); a repeat, another revision or an unknown id answers `200` with nothing to store (`WebhookTest::testARepeatedDeliveryIsAppliedOnce`, `testAnIdThisForumDoesNotWaitForIs200AndChangesNothing`); a record the database refuses never answers `2xx` (`WebhookTest::testAVerdictTheDatabaseRefusesToRecordIsNeverAnswered2xx`: the driver's error reaches the webhook, which phpBB's database layer and `msg_handler` answer with `503`), nor does a signal of an earlier revision that cannot be filed (`SupportAfterDecisionTest::testASignalThatCannotBeFiledIsClaimedAgainOnTheNextDelivery`). A disabled or overloaded board runs the receiver (`event/webhook_access.php`; `WebhookAccessTest::testADeliveryPassesADisabledAndAnOverloadedBoard`, the live board's `test_what_the_webhook_answers_while_the_board_or_the_extension_is_off`) |
| `F11` | 0.3.0: a `503` never invalidates the key; the key store's three (`klucz_odtwarzany`, `magazyn_kluczy_nieuzgodniony`, `magazyn_niedostepny`) are transient: the post stays pending, the same key is tried again after `ponow_za_s` | no new behaviour: `submitter::send` retries every `503` with the body's `ponow_za_s` and starts the shared pause (`PAUSE_UNAVAILABLE`, the code kept) and never calls `settings::record_error`, which only a `4xx` other than `408`/`429` reaches (F5b); a configuration error is any other `4xx` (F5b), and of those only a `401` says the key itself is refused. `controller\acp::pause_text` shows the pause with the `kod` and that the extension waits (`MINOS_PAUSE_KEYSTORE`), never an invalid key. The `Retry-After` header is not read: the body carries the same number and the transport returns status and body only. `SubmitterTest::testAKeyStoreRefusalIsTransientAndTheSameKeyIsTriedAgain`, `testAKeyStoreRefusalEndingAfterTheTimeoutAppliesTheFailureModeAtOnce` (F5c), `AcpControllerTest::testAKeyStoreRefusalIsShownAsAPauseWithItsCodeNeverAsAnInvalidKey`, `AcpNoticeTest::testAKeyStoreRefusalIsNotAMissingConfiguration` |
| `S1` | `tekst` is what the reader sees, `title`/`alt` included; nothing hidden is added | a `title` or `alt` goes right after the whole word its element ends in, never into a word (`forum::place_attributes`; `SubmitterTest::testATitleStandsBesideItsWordAndNeverInsideOne`). Only a board's own BBCode carries them: phpBB 3.3's default `[img]`, `[url]` and `[flash]` have none. Never alone (F7); nothing a reader does not see is added. Otherwise: quotes with their author line, markup left out, a labelled link as its label (`SubmitterTest::testAQuoteIsSentWithItsAuthorAndAPostOfOnlyAQuoteIsHeld`, `testFormattingStaysHomeAndLinksAreCounted`, `testTitleAndAltTextIsAssessedWithTheRest`, `RealFormatterFixtureTest::testTheTextSentIsTheTextAReaderSees`) |
| `S2` | links, domains, first post; never account data; an image's address is not a link | `forum::meta`, `links_of` (no `<URL>` inside `MEDIA_ELEMENTS`; `author_first_post` left out for a guest); `SubmitterTest::testMetaHoldsOnlyTheAllowedSignals`, `testTheRequestNeverCarriesAnEmailAnIpOrAUserId`, `testLinkDomainsAreTheRegistrableDomainsOfTheLinksAtMostTen`, `ListenerTest::testAnImagesAddressIsNeitherCountedAsALinkNorItsDomainSent` |
| `S3` | an edit of a waiting post is `<id>.<n>`; an older revision's verdict is ignored | `listener::hold_for_assessment` (mode `edit`, by the author or a moderator), `pending_store::restart`, `submitter::item_id`; `ListenerTest::testAnEditOfAWaitingPostIsAssessedAgainUnderANewRevision`, `WebhookTest::testAVerdictForTheTextBeforeAnEditIsIgnored`, `LateVerdictTest::testAnEditOfAPostHeldByATimeoutIsAssessedAgainAndTheOldVerdictIsDropped` |
| `S4a` | above 3000 characters: the beginning is assessed, the decision is `nieocenione` | `forum::first_chars`, `verdict_applier` (`truncated`); `SubmitterTest::testTheTextIsTheFirst3000CharactersOfThePlainText`, `WebhookTest::testSafeAboutTheBeginningOfALongerPostIsNotAVerdictOnThePost`, `testABlockOfTheBeginningOfALongerPostStillBlocks` |
| `S4b` | the note about a cut post | `MINOS_MCP_TRUNCATED` ("wpis dłuższy niż 3000 znaków — oceniono początek", the rule's wording) in the MCP; `WebhookTest::testAHeldLongerPostCarriesANoteForTheModerator` |
| `S4c` | `ocenzurowane` on a cut post is never applied automatically | `verdict_applier::decide` (`truncated`); `WebhookTest::testCensoredTextOfAPostLongerThanTheAssessedPartIsNeverPublished` |
| `S5` | a topic's title (a visible reply subject, a poll) is part of `tekst`; a title is never changed | `forum::text_of`, `title_of`, `poll_of`, `masked_body`; `SubmitterTest::testANewTopicIsSentWithItsTitleFirst`, `testAReplyCarriesOnlyASubjectItsAuthorWrote`, `testATopicsPollIsSentWithItsQuestionAndOptions`, `WebhookTest::testAMaskThatTouchesTheTitleIsLeftToAModeratorAndTheTitleIsNeverChanged`, `testAMaskThatTouchesThePollIsLeftToAModeratorAndThePollIsNeverChanged` |
| `S6` | an edit of a published post is reassessed (after the capacity decision) | not implemented yet, as the rule itself allows until the gateway's capacity decision: an edit of a post published on a verdict, or unassessed after `nieocenione` or a refusal, is left to phpBB (`ListenerTest::testAnEditOfAPublishedPostIsLeftToPhpbb`); one the fail-open time-out published is reassessed (S3) |
| `S7` | a post the platform holds is sent and annotated (after the capacity decision) | not implemented yet, as the rule itself allows until the gateway's capacity decision: a post phpBB queues anyway (no `f_noapprove`) is left to the moderators and not sent (`ListenerTest::testAPostPhpbbQueuesForAModeratorAnywayIsNotSent`) |
| `A1` | the digest of the sent text is checked before applying | `sent_md5` stored before the request (`mark_sending`), compared in `verdict_applier::apply`; `LateVerdictTest::testAVerdictIsNeverAppliedToTextOtherThanTheTextSent`, `WebhookTest::testAVerdictThatOvertakesTheGatewaysAcceptanceStillChecksTheTextSent`, `testARecordedVerdictWithoutTheDigestOfTheTextSentIsNotApplied` |
| `A2a` | a mask has the sent length and differs only in `█` | `forum::masked_body`; `WebhookTest::testAMaskedTextThatDoesNotFitThePostIsLeftToAModerator` (shorter, longer, another character changed) |
| `A2b` | what was sent is what is stored | `forum::masked_body` (the text sent equals phpBB's `unparse()` of the post); `WebhookTest::testAMaskedTextThatDoesNotFitThePostIsLeftToAModerator` (BBCode, a quote) |
| `A2c` | the write is checked and read back | `forum::replace_text` in the applier's transaction (affected rows, the text read back); `WebhookTest::testAMaskedTextThatCannotBeStoredKeepsThePostQueuedAndNeverPublishesTheOriginal` |
| `A2d` | the mask is shown to the moderator | `mask_manual`, `mask_failed` with `masked_text` in the MCP and the ACP list; `WebhookTest::testCensoredWithHoldKeepsThePostQueuedWithTheMaskedTextForTheModerator`, `AcpControllerTest::testAMaskedTextLeftToAModeratorIsShownInTheList` |
| `A2e` | never the original instead of a failed mask | the applier rolls back and holds (`mask_failed`); a post with `wsparcie` the failure mode published stays as it was (A7); `WebhookTest::testAMaskedTextThatCannotBeStoredKeepsThePostQueuedAndNeverPublishesTheOriginal`, `LateVerdictTest::testALateMaskThatCannotBeStoredTakesThePostBackToTheQueue` |
| `A3` | fail-open is marked; a late verdict applies | `approved_at`, `approved_md5`, `forum::untouched_since_approval`; `LateVerdictTest::testTheFailOpenModesOwnApprovalIsMarked`, `testALateBlockTakesThePostBackToTheQueue`, `testAChangeSinceTheFailOpenApprovalStands` |
| `A4` | notifications once, sent by the plugin where approval sends none | `forum::approve` sends what the MCP's approval would; the queue e-mail held back until the outcome (`notify_queue`, `announced`); `NotificationTest::testANewTopicsApprovalNotifiesEachKindOnce`, `testAPostLeftInTheQueueSendsTheModeratorsExactlyOneEmail`, `LateVerdictTest::testALateSafeVerdictConfirmsThePostWithoutNotifyingAgain` |
| `A5` | a hold is the platform's own state | phpBB's approval queue (`force_approved_state` = `ITEM_UNAPPROVED`, `ITEM_REAPPROVE` after an edit of a published post); `ListenerTest::testANewPostIsHeldAndSent` |
| `A6` | a late verdict also applies to a post the failure mode held | `pending_store::record_verdict` (a `held` row whose verdict is `timeout`), applied as in time; `LateVerdictTest::testALateVerdictForAPostHeldByTheFailClosedModeIsApplied`, `testALateVerdictForAHeldPostAModeratorApprovedIsIgnored` |
| `A7` | `wsparcie`: an active signal in the moderators' queue, whatever the verdict | An active signal in the MCP: a held post stays in the approval queue, marked "potrzebne wsparcie", with the queue e-mail; a published post gets a report in "Reported posts" (by the guest, reason "other"), also after a person's decision and for the text before an edit, with a note saying so; `LOG_MINOS_SUPPORT` beside each. Never deleted, rejected or hidden automatically; `SupportAfterDecisionTest`, `WebhookTest`, `LateVerdictTest` |
| `A8` | the plugin's own data (the original, the verdicts) is kept 30 days; the platform's records follow the forum's rules | `sweeper::RETENTION_S`, `pending_store::prune`, also while switched off; the moderator log and phpBB's reports stay under the forum's rules (README, "Zadanie cron"); `SweeperTest::testFinishedRowsAreForgottenAfterThirtyDaysAndWaitingOnesAreNot`, `testSwitchedOffFinishedRowsAreStillForgottenAfterThirtyDays` |
| `R1` | 0.3.0: a moderator's decision against a verdict is reported; nothing else is | `event\decisions` (`core.set_post_visibility_after`, `core.disapprove_posts_after`; user, permission, author), `reporter::decided` (the verdict rows that count; `truncated`); `ReportDecisionTest::testAModeratorRestoringABlockedPostReportsItOnce`, `testHidingAPublishedPostTheGatewayLetThroughIsAReportToBlocked`, `testNothingIsReportedForAPostWithoutAVerdict`, `testThePluginsOwnDecisionsAreNeverReported`, `testTheGuestsOwnChangeIsNeverAModeratorsEvenInTheGuestsRequest`, `testAPersonWhoIsNotAModeratorIsNotReported`, `testAnAuthorDeletingTheirOwnPostIsNotAModerationDecision`, `testADecisionThatAgreesWithTheGatewayIsNoReport`, `testSwitchedOffNoDecisionIsTakenUp`. a whole topic of several posts soft-deleted is no report, a single-post topic is (`ReviewFixesTest::testAWholeTopicSoftDeletedIsNoReportPerPost`, `testASinglePostTopicHiddenByAModeratorIsAReport`). odstępstwo (what phpBB cannot tell): a moderator's soft delete for a reason unrelated to the verdict is read as "hide"; a held `ocenzurowane` post a moderator approves is no report (R1 lists only the block and the hide) |
| `R2` | 0.3.0: the report carries the id as sent, `wersja`, the two labels, the profile | `pending_store::record_verdict` (`wersja`), `mark_sending` (`sent_profile`), `reporter::decided` (first sorted category), `report_sender::send_report`; `ReportDecisionTest::testTheProfileIsTheOneThePostWasAssessedOn`, `testTheItemIdIsTheRevisionTheVerdictWasGivenFor`, `ReportSenderTest::testTheRequestIsExactlyTheContractsTableWithoutTheConsent`, `testAVerdictWithoutAWersjaOrACategoryGoesWithNulls` |
| `R3` | 0.3.0: the text only behind a consent that is off by default, read when the report is sent | `settings::consent`, migration `report_queue` (`0`), `controller\acp`, `reporter::assessed_text` (A1 digest), `report_sender::send_report` (the row, the consent, the switch and the key read from the database after the claim, `settings_reader`); `ReportDecisionTest::testTheConsentIsOffOnAFreshInstallAndAnUpgrade`, `testTheTextIsKeptOnlyWithTheConsentAndOnlyAsAssessed`, `testATextChangedSinceTheAssessmentIsNeverKept`, `ReportSenderTest::testWithTheConsentTheTextThatWasAssessedGoesWithZgoda`, `testTheConsentIsReadWhenTheReportIsSentNotWhenItWasQueued`, `testATextThatIsNotTheOneAssessedNeverGoes`, `OverlapTest::testAConsentWithdrawnDuringARunStopsTheTextsThatWait`, `testATextWithdrawnDuringARunIsNotSentThoughTheConsentIsOnAgain`, `testAConsentOffInTheDatabaseOnlyIsSeenDuringARun`, `AcpControllerTest::testTheConsentIsOffByDefaultAndTheFormExplainsWhatLeavesTheForum` |
| `R4` | 0.3.0: `200` is final; `wylaczone` no error; `odrzucone` told; `502`/`429`/`503`/other `5xx`/time-out resent; other `4xx` never | `report_sender::send_report`, `settings::record_text_lost`; `ReportSenderTest::test200IsFinalAndNoOutcomeButOdrzuconeIsAnError`, `testARefusedTextIsToldToTheAdministratorAndNeverSentAgain`, `testAnAnswerThatDidNotCountTheReportKeepsItForTheSameRequestAfterPonowZaS`, `testWithoutPonowZaSThePauseStartsAtAMinuteDoublesAndStopsAtAnHour`, `testNoAnswerAtAllKeepsTheReportToo`, `testARunStopsAtTheFirstAnswerThatAsksToWait`, `testAnyOther4xxIsAConfigurationErrorLoggedByItsCodeAndNeverResent`, `testSwitchedOffAWaitingReportIsKeptNotSent`, `testAFailingReportNeverStopsTheOthers` |
| `R5` | 0.3.0: one report per moderator decision; a retry is not a second | `pending_store::set_decided` in the queuing transaction (`reporter::decided`); `ReportDecisionTest::testOneReportPerDecisionAndAReversalIsANewDecision`, `testARetryOfAReportIsNotASecondOne`, `testAnEditStartsAFreshDecisionForTheNewRevision`; one run takes a report (`report_store::claim_report`): `OverlapTest::testOverlappingRunsSendEachReportOnce`, `testOfTwoRunsThatReadTheSameRowOneTakesIt`, `testAClaimIsDatedByTheClockNotByTheRunsBeginning`, `testAReportDeletedMeanwhileIsNotSentAndDoesNotComeBack`, `testAnAnswerThatComesAfterAnotherRunTookTheReportChangesNothing`; a withdrawal is taken the same way and given back when the key was replaced during the run (`testAKeyOrAddressReplacedDuringARunStopsItsWithdrawals`) |
| `R6` | 0.3.0: a withdrawal is kept and sent again until a `200`, also with the plugin off, over a restart, a failing row and a report in flight | `report_store` (`minos_withdrawals`, `minos_relayed`), `reporter::withdraw_all`, `controller\acp` (consent off), `sweeper::sweep` (before the switch, and once more after a text), `report_sender::send_withdrawals`, `prepare_withdrawals` (a consent off without the form); `WithdrawalTest` (every test but R7's), `OverlapTest::testATextWithoutTheGatewaysOwnRefusalCountsAsRelayedAndIsWithdrawn`, `RelayedRecordTest::testAConsentOffWithoutTheSettingsPageIsWithdrawnByTheNextRun`, `testOnlyTheGatewaysOwnConfirmationEndsAWithdrawal`. A withdrawal goes only under its own key (`ReviewFixesTest`: the key, the fingerprint, the refused key change, the consent switched off after its withdrawal; `testAWithdrawalForAnotherKeyIsNotForgottenForItsAge`, `testATextRelayedMoreThanThirtyDaysBeforeIsStillWithdrawnAfterAKeyChange`). One that covers nothing ends with its key (`RelayedRecordTest::testAWithdrawalThatCoversNothingEndsWithItsKey`, `testAWithdrawalThatCoversNothingEndsWithAClearedKeyToo`). One of a key that is gone is told and ends after 30 days (`testAReplacedKeysWithdrawalEndsThirtyDaysAfterItWasFoundGone`, `testAKeyThatComesBackSendsItsWithdrawalAndTheDaysStartAnew`, `testAReplacedKeysWithdrawalLeavesTheWaitingTextsOfAStandingConsent`, `testAnEndedWithdrawalOfOneItemKeepsTheRecordOfTheKey`), and is told on every ACP page (`AcpNoticeTest::testAWithdrawalNobodyConfirmsIsToldOnEveryAcpPage`, `AcpControllerTest::testAnEndedWithdrawalIsToldUntilAPageThatToldItIsSaved`). odstępstwo: no ACP control withdraws one id (`withdraw_one` is the service only), nothing in phpBB asks. One refused as an unknown key (`401` `brak_klucza`) under the forum's own key ends on such an answer received 30 days after the FIRST one (`report_store::end_refused`; `RelayedRecordTest::testTheThirtyDaysOfAnUnknownKeyCountFromItsFirstRefusal`, `ReviewFixesTest::testARevokedKeysWithdrawalIsForgottenAfterThirtyDaysNotBefore`, `testAWithdrawalOfOneItemRefusedAsAnUnknownKeyIsForgottenAfterThirtyDays`), counted in the error log by scope only. Every other one stays |
| `R7` | 0.3.0: everything is withdrawn before the key is revoked or the data deleted; a gateway that keeps refusing blocks nothing | `ext::disable_step`, `ext::purge_step` (the reports stop, then one request of 10 s, at most two; told when not confirmed), `controller\acp` (`report_store::texts_relayed_under`), README (the bound, and what is left); `LeavingTest` (every test), `WithdrawalTest::testUninstallingWithdrawsEverythingOnceAndNeverBlocksOnTheNetwork`, `testDisablingTheExtensionAttemptsTheWithdrawalToo`, `testDisablingWithNothingToTakeBackAsksNothing`, `testWithoutAKeyTheUninstallJustGoesOnAndWithoutATableItStillAsks`, `ReviewFixesTest::testDisablingAsksAtOnceAlsoWhileATextIsInFlight`, `RelayedRecordTest::testAReportTheGatewayRefusedDoesNotLockTheKey`, `testARefusalAfterATryWithoutAnAnswerForgetsNothing`; on the live board `test_disabling_withdraws_the_consent_and_tells_when_it_is_not_confirmed`, `test_an_interrupted_disabling_is_told_on_every_acp_page_until_the_settings_are_saved` (`AcpNoticeTest::testAnInterruptedDisablingIsToldOnEveryAcpPage`, `AcpControllerTest::testSavingEndsAnInterruptedDisablingButNotOneThatIsGoingOn`). odstępstwo: phpBB has no switch for the cron task of an extension it still counts as enabled, so the job is not taken off before the withdrawal: a mark in the configuration (`settings::LEAVING`) holds the reports back instead (`LeavingTest::testARunDuringTheDisablingsRequestSendsNoReport`). The consent's setting stays as it was (`testDisablingLeavesTheConsentAsItWas`; the README says so). odstępstwo: a disabled extension runs nothing in phpBB, so a withdrawal the gateway did not confirm is not sent again until the extension is enabled again: the administrator is told |
| `P1` | the archive carries no lock file, tests or mock, and pins the client | `bin/package.php`, `.github/scripts/check-release-archive.sh`; the lock at the tag `v0.3.0`; `PackageTest::testNoLockNoDependencyManifestNoTestsNoMock`, `testThePackageVerifiesTheGatewaysSignatureWithoutComposer` |
| `D1` | this file is the one source; `CLAUDE.md` points at it, `docs/development.md` maps it | `CLAUDE.md` (one line), this table; `tests/Repo/ClaudeRulesTest.php` |
| `D2` | shared compliance scenarios in `scenarios/` | odstępstwo: client-php has no scenarios yet (v0.3.0 ships none; minos-moderation/minos#44, step 5) |

`A8` also holds for the report queue: a report, text included, is forgotten 30 days after it was
queued (`report_store::prune`, `ReportSenderTest::testAWaitingReportIsForgottenWithItsTextAfterThirtyDays`).

```bash
composer install
vendor/bin/phpunit
```

No phpBB checkout is needed (the live board is a suite of its own: "The live board").
`tests/stubs/` declares the phpBB and Symfony classes the
extension names, with only the members it calls and phpBB 3.3's signatures;
`content_visibility` and `notification\manager` are also fakes that record every call, and
`report\handler_factory` hands out `tests/Fake/ReportHandler.php`, phpBB 3.3's post report
handler over the test tables (its permission check, its `core.report_post_auth` event, its
refusal of a second open report).
`tests/Fake/Board.php` wires the real services as `config/services.yml` does over SQLite
tables shaped like phpBB's (the extension's own table is created from its migration), and
drives phpBB's posting events and the webhook the way phpBB would. A stub member must exist
in phpBB 3.3 with the same parameters; a new one belongs in the API list below.

| Suite | What it proves |
|---|---|
| `tests/Receiver` | Deliveries signed with `Signature::sign` through the controller: good → applied; wrong secret, stale, malformed, another body, an empty or short stored secret → `401`; switched off → `404`; not a payload → `400`; unknown id, other revision, repeat → `200` and nothing; every `kwalifikacja` and both failure modes; longer posts; a masked text that cannot be stored (SQLite triggers), or that touches the title; `wsparcie` (A7: `zablokowane` with `wsparcie` under "delete" held, marked, never deleted; a published post with `wsparcie` - `bezpieczne`, a mask - reported once, by the guest, with phpBB's notification, also from a member's request, whose user and permissions come back; a post someone reported already not reported again; phpBB's permission check skipped for the extension's own report only); a moderator acting first; a verdict the database refuses to record never answered `2xx` (F10); `SupportAfterDecisionTest`: `wsparcie` after a moderator approved or soft-deleted a waiting post, changed a fail-open publication or approved a post the fail-closed mode held, and for the text before an edit - one report and one log entry, the post untouched, also when the gateway delivers again after the report was closed; none without `wsparcie`; a post gone in the error log; a report that fails rolls the claim back for the next delivery; the answer before the application; the gateway's own signature vector. `LateVerdictTest`: the fail-open mark and every late verdict (with `wsparcie`, every verdict that would take the post back - `zablokowane` under either setting, `ocenzurowane` held, with a mask that does not fit or one that cannot be stored - leaves it published and reports it, and a mask that fits is applied and reported, A7), and every change that makes it stand aside. `SignatureTraceTest`: on the gateway's signature vector, the clock 301 s off → the ACP names the clock, the body changed → the secret, no header → the header; the same empty `401` for every reason; nothing secret kept; forgotten by a delivery that passes and by a new secret. `WebhookAccessTest`: `POST` to `app.php/minos/webhook` (at the root or in a directory) passes a disabled and an overloaded board; no other script with that path (`viewtopic.php`, `index.php`, `posting.php`, `myapp.php`, the path left in the name), path or method does. `NotificationTest`: every notification counted by kind, and the queue e-mail delivered through the fake manager's model of phpBB's delivery: none for a post held and published (also back in the queue after an edit), exactly one for a post left in the queue (also a block with `wsparcie` under "delete"), phpBB's own for a post the extension does not hold. |
| `tests/Submission` | The request's shape (URL, headers, id rule, `meta` fields and `link_domains`, no e-mail/IP/user id, the 3000-character cut, a new topic's title first and a reply's own subject, quotes sent with their author line, markup left out, `title`/`alt` kept); a topic's poll (question and options; a new revision when it changes; none in a reply); `202`, `429`/`503` with and without `ponow_za_s`, a `ponow_za_s` past the time-out (the failure mode at once) and the shared pause of sending (every kind; three posts in a minute → one refused request; a post whose wait ends first gets the failure mode unsent) until the next `202`, no answer, `408` and every `2xx` other than `202` (also one naming every item) retried with a pause, a `202` accepting only the items it names, configuration refusals (failure mode, error log with the code only), a redirect, one item spoiling a batch. |
| `tests/Text` | The real phpBB 3.3 formatter's recorded output (`tests/fixtures/phpbb-3.3/`): the `TextUtils` double reproduces it, and the text sent from each recorded post is what a reader sees (formatting inside a word keeps it whole; an image, `[img=WxH]`, an inline attachment, a video and a link with a blank label give nothing, also beside or labelled with only invisible characters - `\p{Cf}`, a lone mark, a control, a blank filler; a letter with its combining mark and a bare or `[url]` address are text). |
| `tests/Posting` | Which posts are held (every post covered; one without text to assess - each F7 fixture of the real formatter, and a text of marks without a base letter (U+034F, U+FE0F, U+0301 with U+20DD), in both modes - the failure mode at once and no request; an address a reader sees sent with its link; an image's or a video's address neither counted in `links` nor in `link_domains`, a linked image counted as its link, a text that is not XML counting every link; an image's title beside text only; only members of the chosen groups - a pending request to join, a guest, a damaged or stale value); edits; the MCP queue mark. |
| `tests/Cron` | Time-outs in both modes, retries, leftovers, pruning (also switched off, which does nothing else), the interval; a run that stops after the first answer asking to wait (`503`, `429`, no answer) and sends the rest after the pause. |
| `tests/Acp` | `VerdictStatsTest`: posted, delivered through the webhook, read on the page - P50/P95 by nearest rank and the counts of the last 7 days, the wait from the 202 to the delivery, an edit forgetting it, no gateway request. Saving, validation (a group the board has not), the group list, the key and secret never shown, the webhook URL without a session id, the gateway's pause with its hour (never the key or a body), what is missing (on the page and, `AcpNoticeTest`, on every ACP page), switching on again re-sending what waited. |
| `tests/Report` | `ReportDecisionTest`: R1 (a moderator's restore, hide and disapproval; never a post without a verdict, the extension's own decisions - also in the guest's request -, a non-moderator, an author, the gateway's own label, a switched-off plugin), R2 (the row's fields), R5 (an event repeated, a reversal, a retry), R3's default and the stored text. `ReportSenderTest`: the request's exact shape, the consent read when sent, every answer of R4, the backoff, the run that stops, the 30 days, a failing row. `ReviewFixesTest`: the review's findings (a withdrawal under another key, the key change refused, a topic soft-deleted whole, the consent off only after its withdrawal, a failing prune, an uninstall with a text in flight, no raw markup in the consent text). `WithdrawalTest`: the consent form, R6 (retries on every answer, a `4xx` that stays, switched off, a restart, a failing row, a report in flight) and R7 (`ext::purge_step`). `OverlapTest`: what another request changes while a run waits for the gateway (the consent, the switch, the key, the row; two runs), by `Board::another_process()`, a second copy of the configuration on the same database. `LeavingTest`: disabling and deleting the data (the order, a text on its way, each answer that confirms nothing, the tables of 0.2.0, an interrupted disabling), through `tests/Fake/Extension.php`. `RelayedRecordTest`: what locks the key, a consent off in the database only, the thirty days, withdrawals that cover nothing, the migration from 0.2.0. `KeyReleaseTest`: what releases the key field and what does not (another key, another address, a key set back, a run older than the refusal), and how the withdrawals of a replaced key end. Only fakes: the recording transport and the board; the same routes over HTTP, on the mock, are in `tests/EndToEnd`. |
| `tests/Extension` | phpBB's metadata rules, the migration defaults, the 20-minute floor, the service wiring against the constructors, the route, the bundled client's location. `PackageTest`: packs from the repository's vendor/ and checks every entry, the shipped composer.json, and the unpacked package verifying the signature vector without Composer. |
| `tests/EndToEnd` | The mock gateway of `client-php` (as Composer installs it) and its worker as real processes; the forum stand-in (`forum_router.php`) serves the real webhook controller over the same SQLite board; `foreign_router.php` answers at the gateway's address as something else would (a 200 naming every item, a 408), which is retried until the mock's 202. A7 after a person's decision over HTTP: a post approved, or edited, before its `[minos:blokuj] [minos:kategoria=samookaleczenie] [minos:dwa-razy]` verdict - delivered twice, one report each, the approval and the new text's own verdict standing; none without `wsparcie`. `ReportRoutesTest` (the mock of v0.3.0, the report and withdrawal routes over the real cURL transport, through `mock_error_router.php`, which adds the mock-only `X-Minos-Mock-Error` header): a report with and without consent (`przekazanie` `przekazane`, `bez_tresci`, `wylaczone`, `odrzucone`), a withdrawal of one item and of everything taking the relayed text out of the mock's `relayed.json`, the three key-store `503`s on a report and on a withdrawal (queued, resent after the `Retry-After` the mock names, the key untouched), and a key the mock does not know (`401 brak_klucza`) releasing the key-change lock. What it cannot test: the real gateway, the review's own retention, and a revoked key that the real gateway answers differently from the mock |
| `tests/functional` | Not in `vendor/bin/phpunit`: the extension's package on a live phpBB 3.3 board with phpBB's own harness and the mock gateway (see "The live board"). |
| `tests/Repo` | The Claude Code rules, checked as properties of the agent files (a read-only agent lists its tools and none that writes - without the line it inherits all; a Sonnet agent that writes names every risk path in its "Risk list" block and none in its "You may change" block), each property broken once by an agent in `tests/Repo/fixtures/` that the check must reject; the language files; no PHP 8-only functions. |

CI runs everything on PHP 7.4 and 8.3, plus `php -l` over every file, a package build and
the functional suite on a live board (job `phpbb-functional`, on PHP 7.4 and 8.3).
Every action the workflows use is pinned to a full commit SHA with its version in a comment
(`uses: owner/action@<40-hex sha>  # v1.2.3`), the same SHA in `tests.yml` and `release.yml`;
to refresh a pin, resolve the release's tag to its commit (`git ls-remote
https://github.com/<owner>/<action> refs/tags/<tag>`, the peeled `^{}` line for an annotated
tag), check that the commit belongs to that release, and change the SHA and the comment
together everywhere the action is used.

## The live board

`tests/functional/moderation_test.php` runs the extension on a real phpBB 3.3 board, with
phpBB's own functional test harness (`phpbb_functional_test_case`, `tests/` of phpBB's
repository): the harness installs a board on MySQL, the board is served over HTTP, and the
tests drive it as a browser would (Goutte), logging in, posting, using the ACP and the
extension manager. The extension is installed from its own package (`bin/build-zip.sh`,
unzipped into `phpBB/ext/`), the functional tests and `phpunit.functional.xml.dist` beside
it; the mock gateway runs from the repository's `vendor/` (`MINOS_MOCK_PATH`), with an
invented key and secret. Scenarios, in order on one board: enabling the extension (its
table, every migration, starts switched off, the ACP page and the webhook URL); a post by a
registered user (`f_noapprove` by phpBB's defaults) held, ONE item in the mock's queue, the
mock's signed delivery through `app.php/minos/webhook` publishing it; an image beside U+200B,
and one beside a lone mark U+FE0F (which phpBB stores), held and sent nothing (F7); a mask (the reader sees
`██████`); `zablokowane` held, with the MCP queue's mark and details; `zablokowane` with
`wsparcie` under the "delete" setting held, never deleted, e-mailed once and marked
"potrzebne wsparcie" in the MCP (A7); `bezpieczne` with `wsparcie`, and a late `zablokowane`
with `wsparcie` after a fail-open publication (the wait moved back, phpBB's cron route
running the task), both still published and read by a guest, each with one report by the
guest in the MCP's "Reported posts", its text in the report's details (A7); a post approved
in phpBB's own MCP form before its `zablokowane` with `wsparcie`, delivered twice under
"delete": still published, one report, noted "po decyzji moderatora" (A7); a delivery signed with
another secret and one 301 s old refused with the same empty `401`, nothing applied, traced
for the ACP (the clock named) and forgotten after the gateway's own delivery; the webhook while the
board is disabled, the assessment switched off and the extension disabled; on a disabled
board, the webhook's path after another script (`viewtopic.php`, `posting.php`) kept closed;
disabling with the consent on and a gateway that does not answer (told in the extension
manager's message and the error log, finished by the cron task once enabled again; nothing said
when confirmed); an interrupted disabling told on every ACP page until the settings are saved; an
update from the tables of 0.2.0; "Delete data" with a gateway that does not answer, told too;
"Delete data"
removing the table, every `config` and `config_text` value, the ACP modules and the
migrations. The queue e-mail to moderators (audit R20, K-60) is checked in phpBB's own e-mail
queue (`cache/<environment>/queue.php`; phpBB queues e-mails by default) for an administrator
subscribed to it (`notification.type.needs_approval`): none while a post waits, none when it
is published, exactly one when it is left to the moderators.

How the harness comes up, from phpBB's checkout at `6c75df1` (`tests/RUNNING_TESTS.md`,
`.github/setup-phpbb.sh`, `tests/test_framework/`): the tests run from the checkout's root
(`tests/bootstrap.php` sets `$phpbb_root_path = 'phpBB/'`) with phpBB's own PHPUnit; the
database and the board's URL come from the environment (`PHPBB_TEST_DBMS`, `..._DBHOST`,
`..._DBPORT`, `..._DBNAME`, `..._DBUSER`, `..._DBPASSWD`, `PHPBB_FUNCTIONAL_URL`), the
database must exist (the harness empties it and installs the board in-process through
phpBB's installer, writing `phpBB/config.php`), and any web server serving `phpBB/` at that
URL will do: phpBB's CI uses nginx and PHP-FPM; this job uses PHP's built-in server with four
workers (`PHP_CLI_SERVER_WORKERS`), which also gives `app.php/minos/webhook` its path. On
PHP 8 the harness needs phpBB's dependency swap (PHPUnit 9, `misantron/dbunit`), which
`bin/phpbb-checkout.sh --tests` does as phpBB's CI does. Two quirks of the harness, not of
real boards: it installs `server_protocol` and `force_server_vars` swapped (`'0'` and
`'http://'`), which makes every absolute URL `//host/...` without its port, so the tests reset
`force_server_vars` to a new board's `0`; and it leaves `cache/<environment>/queue.php` from an
earlier run, which the tests remove.

```bash
bash bin/phpbb-checkout.sh /tmp/phpbb --tests
composer install --no-dev
unzip -q "$(bash bin/build-zip.sh | tail -n 1)" -d /tmp/phpbb/phpBB/ext/
mkdir -p /tmp/phpbb/phpBB/ext/minos/moderation/tests
cp -R tests/functional /tmp/phpbb/phpBB/ext/minos/moderation/tests/
cp phpunit.functional.xml.dist /tmp/phpbb/phpBB/ext/minos/moderation/
# a MySQL database phpbb_tests and a user for it; then, in /tmp/phpbb:
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8080 -t phpBB &
PHPBB_TEST_DBMS='phpbb\db\driver\mysqli' PHPBB_TEST_DBHOST=127.0.0.1 PHPBB_TEST_DBPORT=3306 \
PHPBB_TEST_DBNAME=phpbb_tests PHPBB_TEST_DBUSER=<user> PHPBB_TEST_DBPASSWD=<password> \
PHPBB_FUNCTIONAL_URL=http://127.0.0.1:8080/ MINOS_MOCK_PATH=<this repository>/vendor/minos-moderation/client-php/mock-gateway \
phpBB/vendor/bin/phpunit -c phpBB/ext/minos/moderation/phpunit.functional.xml.dist
```

What the live board showed (2026-10-28, phpBB 3.3.19 at `6c75df1`, PHP 8.3, MySQL 8.0):

- **The webhook while the board is disabled** (ACP "Disable board", also a board over its
  load limit): `app.php` answered `200` with phpBB's "board disabled" page before any route
  ran (`user::setup()` -> `trigger_error()`), so the gateway took the delivery as done and the
  verdict was lost (a bot gets `503`; the gateway is not one). Since the review of #7,
  `event/webhook_access.php` keeps the webhook open (see "Decisions worth knowing"); the suite
  delivers to a disabled board and sees `200` with the controller's empty body, while
  `POST viewtopic.php/minos/webhook` gets phpBB's "board disabled" page without the topic and
  `POST posting.php/minos/webhook` by a member posts nothing; the verdict
  applied and every other page still disabled.
- **The webhook while the extension is disabled** in the extension manager: `404`, phpBB's
  HTML page (the route does not exist); the gateway retries until its TTL. Switched off in the
  extension's settings: `404` with an empty body, from the controller.
- **phpBB requires an enabled extension's `vendor/autoload.php`** when there is one
  (`di\container_builder`, the extensions' autoloaders). The package ships none (see
  "Composer"); a clone with `composer install` (development packages) maps `phpbb\` onto
  `tests/stubs/` and breaks the board (`500` on every page). Install from the package.
- The queue e-mail to moderators (K-60), the MCP marks, the masked text as readers see it, the
  ACP form, "Delete data" and switching on again (a new revision, F9): as described above.

## Text fixtures

`tests/fixtures/phpbb-3.3/*.json` record, for invented posts only, what phpBB 3.3's real
formatter stores (`xml`) and what its `clean_formatting()` and `unparse()` make of it, with
the phpBB commit and version they came from. `tests/Text/RealFormatterFixtureTest.php` holds
the `TextUtils` double and the extension's own text to them. To regenerate them (a session
with network; the checkout stays outside the repository; `bin/phpbb-checkout.sh` fetches the
same commit the live board uses):

```bash
bash bin/phpbb-checkout.sh /tmp/phpbb
php bin/phpbb-text-fixtures.php /tmp/phpbb tests/fixtures/phpbb-3.3
```

The generator builds phpBB's s9e factory, parser and utils as phpBB's own unit tests do
(`set_s9e_services()` with the default BBCodes and the smilies and style of
`tests/text_formatter/s9e/fixtures/default_formatting.xml`), parses each text with BBCode,
smilies and links on, and writes one file per text. A new text goes into its `$corpus`.
The current fixtures come from commit `6c75df15811d706e60694df86ccd487c98159656` (phpBB
3.3.19, 2026-09-28).

## The mock gateway

`minos-moderation/client-php` ships a mock of the B2B route and its delivery worker
(installed at `vendor/minos-moderation/client-php/mock-gateway/`; its manual is that
repository's README, "The mock gateway"). Verdicts come only from markers in the text:
`[minos:blokuj]`, `[minos:cenzuruj]` with `[[fragments]]`, `[minos:nieocenione]`,
`[minos:kategoria=samookaleczenie]` (sets `wsparcie`), `[minos:dwa-razy]`,
`[minos:zly-podpis]`, `[minos:stary-podpis]`, `[minos:cisza]`. Never send real users' posts
to it: it keeps its queue as plain JSON on disk.

Against a development phpBB, with the extension installed there from its package
(`bash bin/build-zip.sh`, unzipped into `ext/`; never a clone with `composer install`, see
"Composer"):

```bash
export MINOS_MOCK_WEBHOOK_URL=http://localhost:8080/app.php/minos/webhook   # your board
php -S 127.0.0.1:8100 -t vendor/minos-moderation/client-php/mock-gateway/public   # terminal 1
php vendor/minos-moderation/client-php/mock-gateway/bin/worker.php                # terminal 2
```

In the ACP set the gateway to `http://127.0.0.1:8100` (plain `http` is accepted only on the
loopback), the key `wgb2b_atrapa_minos_0000000000000000` and the secret
`atrapa-minos-sekret-webhooka-tylko-lokalnie` (the mock's defaults), then post as a user
with `f_noapprove` who is not a moderator. `tests/EndToEnd/MockGatewayTest.php` does the
same without phpBB.

## Composer

`composer.json` requires `minos-moderation/client-php` at `^0.3` from its GitHub
repository (a `vcs` repository entry: the client is not on Packagist); `composer.lock` pins
the tag: `v0.3.0`, commit `37d6fad8` (`Signature::check`, the report routes' contract). Moving to a newer client is a
pull request of its own with a reviewed `composer update minos-moderation/client-php` to a
tag (widen the constraint first when the tag is outside `^0.3`), whose lock diff shows only
that package's entry and the content hash; never a commit of the client's `main`. The
extension never forks the client's verification.

phpBB 3.3 requires an enabled extension's `vendor/autoload.php` when there is one
(`di\container_builder`; seen on the live board). The package ships none: a second Composer
class loader next to phpBB's own is avoided, and this repository's development autoloader
would map `phpbb\` onto `tests/stubs/` (a clone with `composer install` on a board breaks
it). So `client_loader.php` maps `Minos\Client\` onto
`vendor/minos-moderation/client-php/src/` itself. `bin/build-zip.sh` installs the client from `composer.lock` without development
packages; `bin/package.php` packs what phpBB loads and the client's `src/*.php` and
`LICENSE` only - no `composer.lock`, no dependency manifest, no tests, no mock. The
extension's own `composer.json` ships, reduced to its metadata, because phpBB's
`metadata_manager` refuses an extension without it.

## Releasing

The version lives in ONE place the release workflow checks: `"version"` in `composer.json` (it ships in the package, and phpBB's extension manager shows it; `ext.php` declares none). The repository
keeps no changelog; the release notes are GitHub's generated ones. The workflow, not a
person, creates the release, and only after its checks pass.

1. Set `"version"` in `composer.json` to the new release, `<version>` below, in a pull request, and merge it. On every pull request the `release-archive` job
   of `tests.yml` already runs the release build and checks against the declared version.
2. The dry run on `main`: Actions → Release → "Run workflow", branch `main`, the tag to
   be (`v<version>`). It builds and checks exactly as a tag push does and keeps the zip
   as the run's `release-archive` artifact (7 days); see it green.
3. The owner creates and pushes the TAG ONLY, on the commit the dry run checked, from a
   local clone: `git tag -a v<version> -m v<version> <commit>` and `git push origin v<version>`.
   Not GitHub's "Draft a new release" form: a tag created there is published together
   with its release, before any check. Tag pushes from Claude Code sessions are refused.
4. The tag's push starts `.github/workflows/release.yml`, which builds `build/minos-moderation-<version>.zip` with `bin/build-zip.sh` on PHP 7.4 and lists it,
   failing on any hit: `composer.lock`, `tests/`, `phpunit*`, the mock gateway, `.git*`, `CLAUDE.md`, `.claude/`, `.github/`, Composer's `installed.json`; it also fails unless `minos/moderation/LICENSE` is inside and not
   blank, and the shipped `composer.json`'s `"version"` equals the tag without the `v` (the message names both). Only
   then the `publish` job creates the release with the zip attached (`--verify-tag`,
   generated notes, a pre-release for a tag with `-`). gh creates it as a draft, uploads,
   then publishes, so a failed upload leaves a draft, never a release without its asset.

When a release for the tag already exists at that point, `publish` fails and attaches
nothing: such a release was published unchecked. Delete it (keep the tag) and re-run the
failed jobs. Nothing replaces an asset (`--clobber` is never used), so a second upload
fails loudly. A failed check publishes nothing: delete the tag, fix `main`, start again
from step 1. By hand: `bash bin/build-zip.sh`, then `.github/scripts/check-release-archive.sh build/minos-moderation-<version>.zip v<version>`.

An installed board updates by disabling the extension, replacing its files and enabling it:
phpBB runs new migrations only on enabling (`extension\base::enable_step()`), so files
replaced under an enabled extension meet a schema without their columns. The README says so
("Aktualizacja"); a release that adds a migration must not be installed otherwise.

Nothing in this repository enforces that only the owner tags (the session refusal lives
outside GitHub): the owner should add a tag ruleset on `v*` that only they may bypass, or
a `release` environment with a required reviewer on the `publish` job.

## phpBB APIs

Checked on 2026-09-30 against phpBB's own source, branch `3.3.x` at commit `6c75df1`
(2026-09-28), which is what the stubs copy:

- `core.user_setup` (triggered in `user::setup()`, `phpbb/user.php:232`, before the check of
  `install/` (`:366`), of `board_disable` (`:382`, skipped when `SKIP_CHECK_DISABLED` is defined
  or for admins and moderators) and of `limit_load` (`:393`, on `$config`, the `config`
  service, whose `offsetSet()` changes the value in memory only); `app.php` calls
  `setup('app')` before routing; `symfony_request::getPathInfo()` and `isMethod()`;
- `core.adm_page_header` (triggered first in `adm_page_header()`, `includes/functions_acp.php`)
  and the ACP template event `acp_overall_header_body_before` (`adm/style/overall_header.html`,
  first thing in `<body>`), checked on 3.3.x at `6c75df1`;
- events `core.posting_modify_submit_post_before` (`data`, `mode`, `post_id`, `forum_id`),
  `core.submit_post_end` (`data` with `post_id`, `post_visibility`, `mode`),
  `core.mcp_queue_get_posts_modify_post_row`, `core.mcp_queue_approve_details_template`,
  the template event `mcp_post_text_before`; `kernel.terminate` after `$response->send()`
  in `app.php`, with phpBB's own terminate subscriber at the lowest priority;
- `submit_post()` honouring `force_approved_state`, committing before its notifications and
  `core.submit_post_end`; `posting.php` showing the "awaits approval" message for it;
- `content_visibility::set_post_visibility()` (ITEM_APPROVED / ITEM_DELETED /
  ITEM_REAPPROVE only; its unapproved → deleted accounting; `post_delete_user` and
  `post_delete_time` written on every change; no notification of its own), and
  `mcp_queue::approve_posts()` as the model for the approval and its notifications
  (`notification_manager::add_notifications()` / `delete_notifications()`); the MCP queue
  listing ITEM_UNAPPROVED and ITEM_REAPPROVE posts;
- polls: `submit_post()` stores a poll of the first post in `TOPICS_TABLE.poll_title` and
  `POLL_OPTIONS_TABLE` (`poll_option_id` in order, `poll_option_text`), both parsed as a post
  is (`message_parser::parse_poll()`, rendered by `viewtopic.php` with
  `generate_text_for_display()`), before `core.submit_post_end`; the poll comes only with the
  first post's form (`$poll` of `core.posting_modify_submit_post_before`, modes `post` and
  `edit`);
- `textformatter\utils_interface::unparse()` (the mask check); `clean_formatting()` is in the
  stub but not used for the text sent (see "Text fixtures"); the XML `s9e\TextFormatter`
  stores (`<r>`/`<t>`, `<s>`/`<e>` markup, `QUOTE author`, `LIST`/`LI`, `CODE`, `<br/>`), run
  through the real formatter for the fixtures;
  `parser_interface::parse()`, `disable_bbcodes()`, `disable_smilies()`,
  `disable_magic_url()` and their `enable_*`; `message_parser` feeding the parser raw text;
- `core.notification_manager_add_notifications` (since 3.1.3-RC1), triggered in
  `manager::add_notifications()` for one type after `find_users_for_notification()`, with
  `notify_users` (user id => the methods: `notification.method.board`,
  `notification.method.email`, ...) to be changed; `add_notifications_for_users()` then
  skips a user already notified about the item by any method (the e-mail method by its
  `notification_emails` record, which `delete_notifications()` leaves); `submit_post()`
  sending `topic_in_queue` / `post_in_queue` for an `ITEM_UNAPPROVED` new post and an
  `ITEM_REAPPROVE` edit with `$data_ary` merged into the data, after its commit and before
  `core.submit_post_end`; `topic::get_item_id()` (the topic) and `post::get_item_id()` (the
  post);
- reports: `phpbb.report.handler_factory` (`get_instance('post')`, a new
  `report_handler_post` per call) and `report_handler_post::add_report($id, $reason_id,
  $report_text, $user_notify)`: `validate_report_request()` reads the post, its topic and its
  forum, triggers `core.report_post_auth` (since 3.1.3-RC1; `forum_data`, `report_data`,
  `acl_check_ary`, which a listener may change), loads the request's user's permissions into
  the request's `auth` (`acl($user->data)`) and checks each of `acl_check_ary` (`f_list`,
  `f_read`, `f_report`) on the forum, then refuses a post with `post_reported`
  (`already_reported_exception`); the reason must exist, and "other" needs a text
  (`empty_report_exception`); the report is inserted with `user_id` = the request's user and
  a copy of the post (`reported_post_text`, ...), `post_reported` and `topic_reported` are
  set, and `notification.type.report_post` is added, whose `reporter_id` is the request's
  user too and which skips that user. Every refusal extends `invalid_report_exception`. The
  reasons phpBB installs: `warez`, `spam`, `off_topic`, `other`; `acp_reasons` refuses to
  delete "other" (`NO_REMOVE_DEFAULT_REASON`). Guests have `ROLE_FORUM_READONLY`, without
  `f_report`. `cron.php` and the cron route (`app.php/cron/<task>`, run on `kernel.terminate`
  by `cron_runner_listener`) run as the request's user, after `session_begin()`;
  `bin/phpbbcli.php` sets only `$user->data['user_id'] = ANONYMOUS`;
- a moderator's decision (checked 2026-12-20 on `6c75df1`): `content_visibility::set_post_visibility($visibility,
  $post_id, $topic_id, $forum_id, $user_id, $time, $reason, $is_starter, $is_latest)` triggers
  `core.set_post_visibility_after` (since 3.1.10-RC1; `visibility`, `post_id` (array), `topic_id`,
  `forum_id`, `user_id`, `time`, `reason`, `is_starter`, `is_latest`, `data`) and is the only path
  of `mcp_queue::approve_posts()`/`approve_topics()` (`ITEM_APPROVED`, as `$user->data['user_id']`),
  `posting.php` restore (`:1242`), `delete_post()` and `mcp_main` soft delete (`ITEM_DELETED`,
  `functions_posting.php:1388`, `mcp_main.php:1212`); `mcp_queue::disapprove_posts()` deletes the posts
  and triggers `core.disapprove_posts_after` (since 3.1.4-RC1; `post_info` by post id, each with
  `forum_id` and `poster_id`); `m_approve` is what phpBB itself requires for both queue actions,
  `m_softdelete` / `m_delete` for deleting;
- `extension\base::disable_step($old_state)` and `purge_step($old_state)`: called again and again
  until they return `false`, with the state the last call returned (`false` before the first); phpBB
  disables first when it purges; the container of a disabled extension has no service of its own, only
  phpBB's (`config`, `config_text`, `dbal.conn`) and parameters (`core.table_prefix`);
- `log_interface::add()` with the `mod` and `critical` modes; `language::lang()` returning a
  missing key as itself; `add_mod_info()` loading `info_acp_*` / `info_mcp_*` files;
- `db\driver\driver_interface` (the members in the stub; nested transactions),
  `config` (`set_atomic($key, $old_value, $new_value, $use_cache)`: an `UPDATE` on condition of the
  stored value, not of the loaded copy; it inserts a name the copy does not have),
  `config\db_text`, `request_interface::raw_variable()`, `auth::acl_get()` with
  `a_`, `m_` and `f_noapprove`, `controller\helper::route()` with `append_sid()` and an empty
  session id, `make_forum_select()`, `add_form_key()` / `check_form_key()`;
- the user groups: `GROUPS_TABLE` (`group_type`, `GROUP_SPECIAL` = 3 for the groups phpBB
  installs: `GUESTS`, `REGISTERED`, `REGISTERED_COPPA`, `GLOBAL_MODERATORS`,
  `ADMINISTRATORS`, `BOTS`, `NEWLY_REGISTERED`, `AI_CRAWLERS`) and `USER_GROUP_TABLE`
  (`user_pending` 1 for a request to join), the guest (`ANONYMOUS`) in `GUESTS`
  (`install/schemas/schema_data.sql`); a special group's name shown through its `G_<NAME>`
  language key, as `\phpbb\group\helper::get_name()` does; `NEWLY_REGISTERED`: `user_add()`
  puts a new account there while `new_member_post_limit` (default 3) is set,
  `session::update_session_infos()` takes it out once `user_posts` reaches the limit, and the
  install gives the group the role `ROLE_FORUM_NEW_MEMBER` (`f_noapprove` NEVER) on the
  forum it creates;
- the ACP module discovery (`acp/*_module` with its `*_info`), the migration tools
  `config.add` (its third argument `is_dynamic` stores the value outside phpBB's config
  cache, and `config\db::set($key, $value, false)` then writes it without emptying the
  cache), `config_text.add` (which keeps an existing value), `module.add`, the schema types, `depends_on()` on
  `\phpbb\db\migration\data\v330\v330`, the cron task base (`is_runnable()`) and the
  `cron.task` tag, and `metadata_manager` (it requires `composer.json` and its fields).

Verified by running on a live board since 2026-10-28 (the `phpbb-functional` job, "The live
board"): enabling the extension and its migrations, the posting events holding a post, the
webhook through `app.php` and `kernel.terminate`, a masked text as readers see it, the "in the
queue" e-mail held back while a post is assessed and sent once when it is left to a
moderator, the MCP queue's mark and details (prosilver), a report by the guest in the MCP's
"Reported posts" with its details, filed through the report handler from the webhook's request
and after a fail-open publication run by the cron route, the ACP form, "Delete data"
(`revert_schema` and the reverted `config.add`, `config_text.add`, `module.add`).

Still not verified by running: the notification e-mails to watchers when the extension
publishes a post (no watcher in the scenarios), the cron task on a live board beyond one run
through phpBB's cron route (a time-out in fail-open; retries, leftovers and pruning are not run
there), MySQL's MyISAM (the job runs InnoDB, MySQL 8.0's default; audit
N1), other databases than MySQL, and the look of the ACP and MCP pages beyond their text. The
area51 documentation was not reachable from the development environment; phpBB's source
was.
