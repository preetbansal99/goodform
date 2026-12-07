# Goodform Mac pilot QA

27 November 2026 · Local review build

**Pilot blocked.** The Mac window, sign-in and workspace opened. The pilot workspace had zero connected accounts and zero posts. Both Instagram connection paths sent an authorization URL without a Meta client ID. The local media URL also failed. Real account connection, history collection, publishing and measurement remain unverified.

## Confirmed findings

| ID | Severity | Finding and evidence |
| --- | --- | --- |
| GF-01 | Blocker | **Instagram connection sends incomplete authorization requests.** In Channels, Instagram offered both direct and Facebook login. The authenticated connection endpoints returned authorization URLs for Instagram and Facebook with a callback URI and an empty client ID. The Mac pilot lacks the required Meta app configuration, and Goodform lets the user continue without explaining that setup is missing. Verified the generated URLs locally before following either link. See [direct controller](app/Http/Controllers/Auth/InstagramController.php) and [Facebook controller](app/Http/Controllers/Auth/InstagramFacebookController.php). |
| GF-02 | Blocker | **The default media URL cannot serve locally stored files.** The pilot uses Laravel's private local disk. Media is serialized with an unsigned `/storage/...` URL. A temporary file placed on that disk returned HTTP 403 at the URL the app generates. The app uses this URL for saved media previews, and the Instagram publisher sends it as an image or video URL. The current loopback server also gives Meta no way to fetch the file from another machine. See [media model](app/Models/Media.php), [app media resource](app/Http/Resources/App/MediaResource.php) and [Instagram publisher](app/Services/Social/InstagramPublisher.php). |
| GF-03 | High | **Repurpose can report completion while a post still awaits review.** The mode labeled “Publish automatically” creates posts in `PendingApproval`, then sets the repurpose item to `Published`. The activity label is “Replicated,” and that item counts toward the replicated total before any post is sent. The human approval gate held in the tests. See [repurpose worker](app/Jobs/Repurpose/ProcessRepurposeItem.php), [count query](app/Actions/Repurpose/ListRepurposes.php) and [labels](lang/en/repurposes.php). |
| GF-04 | High | **Several UI-enabled features have no worker in the local pilot.** The running worker listens to `default`, `analytics`, `social-instagram`, `social-instagram-facebook` and `media-imports`. Feed refresh and webhook delivery use `rss-feeds` and `webhooks`. Other social network queues are also outside this worker's configuration. Those screens can open while their asynchronous work remains unprocessed. See [feed job](app/Jobs/RssFeed/FetchRssFeed.php) and [webhook job](app/Jobs/DispatchWebhook.php). |
| GF-05 | Medium | **The desktop bundle has no service startup or recovery control beyond retry.** The installed bundle opens the local Laravel URL. If the independently started services are down, the Mac window tells the user to check the service and offers “Try Again.” The build compiles the web wrapper and origin policy, and the pilot database currently lives under `/private/tmp`. The services were running during this audit. Service recovery after reboot was unverified. See [Mac wrapper](desktop/macos/main.swift) and [build script](desktop/macos/build.sh). |
| GF-06 | Medium | **The local pilot uses log-only email delivery.** Email-dependent paths such as invitations, password reset and approval notifications do not send messages under the running configuration. An owner can still open and review posts in the app. |
| GF-07 | Low | **Product copy still displays TryPost in the Goodform workspace.** The empty Publish screen says “Welcome to TryPost,” and Repurpose says “TryPost watches the account.” Both are visible on first use. The upstream license and About credit remain applicable. See [Publish copy](lang/en/posts.php) and [Repurpose copy](lang/en/repurposes.php). |
| GF-08 | High | **The review dialog hides Instagram collaborators.** A Chromium test opened the revision review for a synthetic Instagram feed post with a collaborator. The dialog did not show the collaborator's handle. Instagram publishing reads collaborators from the same metadata covered by the approval hash. A reviewer can approve that revision without seeing who will be invited to collaborate. See [review dialog](resources/js/components/publish/PostApprovalActions.vue), [revision hash](app/Support/PostApproval.php) and [Instagram publisher](app/Services/Social/InstagramPublisher.php). |
| GF-09 | Medium | **Real-time connections fail in the local frontend build.** Chromium recorded failed WebSocket connections to the placeholder Reverb endpoint. The shipped asset contains the placeholder app key, and the pilot services do not start a WebSocket server. Publish, Board, post notes and webhook delivery logs subscribe through Reverb. These screens load, and live updates over that connection are unavailable. See [Echo setup](resources/js/echo.ts). |

## Feature checks

| Feature | What was verified | What remains |
| --- | --- | --- |
| Mac app, sign-in and workspace | Native window rendered Channels. Local browser sign-in and authenticated workspace passed. macOS signature, origin-policy tests and Vue type check passed. The web server, database, queue and scheduler were running. | Reboot recovery and standalone startup. |
| Connect and reconnect Instagram | Account picker opened in the local browser. Both authorization URLs were inspected. All 37 direct and Facebook Instagram controller cases passed with test providers. | GF-01 blocks real login. Meta callback acceptance, account permission grants and reconnection need a real eligible account. |
| Collect available history and Insights | Workspace and Insights opened in the empty state. All 760 analytics cases passed, covering backfill, metrics, filtering, scoring inputs, workspace isolation and exports. Two separate Goodform score cases passed. | Live history, followers, metrics and export contents for the business. Each provider determines availability. |
| Create, drafts, templates and media | Ideas and Templates opened. The local composer opened with Save draft and offered to connect a destination before posting. | Saved media previews hit GF-02. A real account draft, media preview and save cycle still needs verification. |
| Brain Studio | Brief form opened, with an explicit setup message for generation. Isolated tests covered brief preparation, consent, workspace isolation and draft handoff with a fake provider. | Hosted generation is disabled because no provider and model are configured. |
| Approve and revise | Approvals opened. All 18 Goodform approval cases passed. They cover owner, API and MCP publication requests, explicit approval, edits, cross-workspace denial, recurrence, repurposing and worker-side revision checks. A separate Chromium test approved a valid synthetic Instagram post after all three checks and confirmed it stayed a draft with no publish job. | GF-08. A real-account browser walkthrough of review, content edits and renewed approval. |
| Schedule, publish and retry | List and week calendar opened. All 24 publishing pipeline cases passed, including worker dispatch, retry and Instagram duplicate prevention with provider fakes. | Actual Instagram publication and provider retry behavior. GF-01 and GF-02 block this check. |
| Trend Desk | Screen opened and showed source readiness. Tests covered public snapshot behavior with fake sources. | All five supported sources show “Setup needed” in the pilot. Live source collection and refresh are unverified. Instagram is listed as outside public Trend Desk coverage. |
| Learning Journal | Empty journal opened and linked to post approvals. Tests covered experiment and observation rules with fake data. | A real approved post, comparison set and later provider observation. |
| Repurpose and other integrations | Repurpose, API Keys, MCP, Webhooks and Feeds screens opened. Repurpose passed 32 of 35 processing cases. API and MCP approval bypass checks passed. | GF-03 and GF-04. The MCP URL is loopback-only, so a hosted client cannot connect directly in this pilot. External callbacks, feeds, and a real repurpose run are unverified. |

## Test runs

- **Initial audit baseline (27 November 2026)**:
  - Focused run: `884` passed, `3` failed (`ProcessItemTest.php`).
  - Complete unit suite: `2,223` passed, `1` skipped (`9,593` assertions).
  - Complete feature suite: `9,441` passed, `443` failed, `5` skipped, `1` todo (`58,664` assertions).
  - Parallel runner failed due to orphan branch with no `HEAD` commit.
- **Post-remediation verification (7 December 2026, after WP-0 through WP-7)**:
  - **Complete unit suite (parallel)**: `2,223` passed, `1` skipped, `0` failures (`9,593` assertions, `23.53s`).
  - **Complete feature suite (parallel)**: `10,020` passed, `5` skipped, `1` todo, `0` failures (`64,379` assertions, `183.96s`).
  - **Total PHP suite**: `12,243` passed, `0` failures (`73,972` assertions).
  - **Frontend & build checks**: `npx vue-tsc --noEmit` exited `0`; `npm run build` exited `0`; `./desktop/macos/build.sh` rebuilt and signed `build/macos/Goodform.app`.
  - **Chromium probes (headless Chrome + Playwright)**: Verified `post-review-dialog-*` renders `@partner_handle` and `Publishing details` before approval on `/schedule?tab=approvals`, and verified `/schedule` and `/schedule/board` connect to `ws://127.0.0.1:8080` with `0` console, page, or WebSocket errors.
  - **Resolved findings**: `GF-01` (fail-fast missing Meta credentials + browser Unified Login return), `GF-02` (signed local media URLs + pre-flight public URL validation), `GF-03` (`ItemStatus::PendingApproval` until sibling posts publish), `GF-04` (full Horizon `--queue=` list in `start-pilot.sh`), `GF-07` (Goodform copy in `lang/en/*`), `GF-08` (`Publishing details` in `PostApprovalActions.vue`), and `GF-09` (`reverb:start` + generated `.env` Reverb keys + `echo.ts` null-broadcaster guard). `GF-05` (reboot recovery) and `GF-06` (log-only local mail) remain as documented local-pilot behavior.
  - Note: Pest Browser plugin tests (`tests/Browser/*`) require `playwright >= 1.63.0` (`package.json` pins `^1.61.1`), so browser verification used direct headless Chrome Playwright scripts against the compiled Vite bundle.

[Test failure inventory](QA_TEST_FAILURES.csv) lists each feature-suite failure, selected browser-suite failure and the reproduced collaborator display defect.

No application code or business account was changed during this audit. No live account was connected or post published. The automated runs used databases separate from the local pilot workspace.
