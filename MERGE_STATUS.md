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

- The locked dependencies installed with PHP 8.5, Composer, and Node. PostgreSQL migrations, the production Vue build, and Vue type checking passed.
- The Mac signature, icon, navigation policy tests, and native launch passed. The signed-in workspace, Brain Studio, Trend Desk, Learning Journal, and system-browser connection handoff opened on this Mac.
- The latest focused PostgreSQL run passed 355 tests and 7,182 assertions. It covered workspace and creator intelligence, the human approval rule, email rendering, Insights exports, MCP access, and Instagram connection setup.
- The full PHP run passed 11,654 tests and reported 462 failures. The largest groups were post parity, scheduling, and publishing tests. Many older scenarios expected direct publication or prepared worker fixtures without a reviewed revision. The full suite still needs a clean run.
- A 115-test follow-up passed after fixing 16 translation checks and registering the ChatGPT connection model. The production Docker definition now builds the Goodform image from this source. Its configuration was parsed, and the image build has yet to run.
- Live Instagram sign-in, publication and measurement still need Meta setup and account authorization. Live Brain Studio generation has not been checked. The public release still needs the full staging flow and a corresponding source distribution plan.

## Source and attribution

The Laravel application is based on `marketingpipelineplan-debug/trypostwithmyversion` (revision `ca2b4eac6dfe7386c39635d82d69aba11e1f8b3d`). Goodform behavior comes from `marketingpipelineplan-debug/project1` (revision `0fafef1c61a806d69e7b7d799cd932cdccb29b56`). The repository and the Mac bundle include the GNU AGPL license. The native Open-Source Licenses menu credits TryPost. The integrated workspace has no GitHub remote linked. Both GitHub source branches still match the revisions above.
