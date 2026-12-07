# Goodform build status

2 December 2026

## Mac review build

The Apple Silicon build is at `build/macos/Goodform.app`. Version 0.1.3 includes the Goodform wave across the workspace, app icon, and branded assets. The signed bundle opens the Laravel workspace in a Swift and WebKit window. The local service listens on `http://127.0.0.1:8946`. The local database, web process, queue worker, and scheduler are separate from the test databases. New Mac pilot accounts default to Dark mode.

A developer can rebuild with `./desktop/macos/build.sh`. Set `GOODFORM_DESKTOP_URL` at build time to use the workspace on its eventual HTTPS domain. The wrapper confines its web view to that origin. During provider authorization, the system browser shows sign-in and returns to the native app after the provider callback. The Mac pilot still needs Meta credentials and provider confirmation of its Instagram callback address.

## Integrated features

- The workspace uses direct social connections and TryPost's existing collectors and publisher. It shows the history and metrics permitted by each source, including incomplete and unsupported coverage.
- Every outbound post requires a human to review the exact stored revision, including owner posts and requests from API, MCP, AI, recurrence, or repurposing. The approval records the decision and keeps the post off the schedule until an explicit scheduling or publishing action. Publishing jobs recheck the approved revision. Preexisting scheduled posts without a revision-bound approval return to review.
- Brain Studio prepares a frozen, inspectable brief from selected evidence. Generation requires explicit consent and a configured provider and model. ChatGPT plan sign-in completed on the Mac and the renewed handoff opens the provider page. The local runtime stores plan credentials server-side. Selected directions enter the regular composer as drafts.
- Trend Desk exposes cached public evidence and coverage for Reddit, X, YouTube, Twitch, and Kick when configured. A failed refresh retains the source's last usable snapshot. The scheduler uses no generative AI calls for this background collection.
- Learning Journal binds an experiment to the approved post revision, freezes a same-channel and same-format comparison set, and measures against a provider observation within one hour of the chosen 24-, 48-, or 168-hour window. Retrospective experiments stay out of Brain Studio's prospective memory.

## Verification and release status

- The locked dependencies installed with PHP 8.5, Composer, and Node. PostgreSQL migrations, the production Vue build (`npm run build`), Vue type checking (`npx vue-tsc --noEmit`), and the `Goodform.app` macOS bundle rebuild (`./desktop/macos/build.sh`) passed.
- The Mac signature, icon, navigation policy tests, and pilot launchd services (`studio.goodform.pilot.{web,queue,scheduler,reverb,instagram-return}`) passed, with Reverb WebSockets verified live on Publish and Board screens with zero console or socket errors.
- **Remediation wave (WP-0 through WP-8, 7 December 2026)**:
  - Established the baseline Git history on `codex/instagram-intelligence` (`3b5d032`, `d454349`), truncated `storage/logs/laravel.log`, and added global analytics HTTP test guarding.
  - Fixed local private media previews (`Media::url()` signed temporary URLs) and unlocked Instagram Image/Story/Carousel publishing with pre-flight public-URL validation (`InstagramPublisher::assertPublicMediaUrl()`), while preserving `FILESYSTEM_DISK=r2`/`s3` in `start-pilot.sh`.
  - Added fail-fast Meta credential guardrails in `InstagramController` and `InstagramFacebookController`, standard-browser Unified Login return handoff in `DesktopSocialAuthorization`, upstream status error logging in `instagram-return.cjs`, and `GOODFORM_PUBLIC_URL` override support in `config/goodform_pilot.php`.
  - Unblocked Brain Studio provider selection (`GoodformBrain::provider()`, `config/ai.php` `ollama` `openai-compatible` entry defaulting to `qwen3:8b`, strict loopback `http://` validation, and `Brain.vue` provider/setup status).
  - Wired Trend Desk manual refresh (`POST workspace/trends/refresh` -> `Trends.vue`) and added optional keyless YouTube Atom RSS and Twitch public GQL fallback collectors.
  - Added `ItemStatus::PendingApproval` for auto-repurpose handoff (transitioning to `ItemStatus::Published` in `FinalizePostPublication` only once all sibling posts publish) and rendered hashed `PostApproval::digest()` publishing details (`collaborators`, `audio`, `trial_graduation`, `is_ai_generated`, `share_to_feed`, `user_tags`, `alt_text`, `thread_replies`) in `PostApprovalActions.vue`.
  - Fixed `ApprovePost` revoked Instagram comment-grant recheck (`GatedFeature::ThreadReplies`), aligned `ApprovePostTool`/`RejectPostTool` with `AuthorizesMcpTool` + `PostPolicy::approve`, and reconciled all stale TryPost test fixtures without weakening `App\Support\PostApproval`.
  - Expanded `start-pilot.sh` `--queue=` to full Horizon parity (`default,posthog,broadcasts,...,webhooks,...,rss-feeds`), started `reverb:start` on `127.0.0.1:8080`, provisioned non-placeholder `.env` Reverb keys, and added null-broadcaster fallback in `resources/js/echo.ts`.
- **Full PHP suite verification (7 December 2026, parallel PostgreSQL run)**:
  - **Unit suite**: `2,223` passed (`9,593` assertions), `1` skipped, `0` failures (`23.53s`).
  - **Feature suite**: `10,020` passed (`64,379` assertions), `5` skipped, `1` todo, `0` failures (`183.96s`).
  - **Total**: `12,243` passed (`73,972` assertions), `0` failures.
- Live Instagram sign-in, publication, and measurement against Meta production endpoints still require operator Meta app credentials (`services.instagram` / `services.facebook` or workspace setup) and public media hosting (`FILESYSTEM_DISK=r2`/`s3` or HTTPS tunnel). Live Brain Studio generation requires an operator API key, ChatGPT plan sign-in, or running local Ollama (`127.0.0.1:11434`).

## Source and attribution

The Laravel application is based on `marketingpipelineplan-debug/trypostwithmyversion` (revision `ca2b4eac6dfe7386c39635d82d69aba11e1f8b3d`). Goodform behavior comes from `marketingpipelineplan-debug/project1` (revision `0fafef1c61a806d69e7b7d799cd932cdccb29b56`). The repository and the Mac bundle include the GNU AGPL license. The native Open-Source Licenses menu credits TryPost. The integrated workspace has no GitHub remote linked. Both GitHub source branches still match the revisions above.
