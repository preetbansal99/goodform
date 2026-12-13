---
name: goodform-review-handoff
description: Enforce Goodform's exact revision-bound human approval invariant before publishing any post.
triggers: [approve, approval, publish, review, handoff, schedule]
---

# Goodform Human Review Handoff Skill

Goodform strictly enforces human-in-the-loop approval bound to exact content digests (`PostApproval::digest()`):

1. Agents MUST NEVER self-approve, force-approve, or bypass `PendingApproval` on any surface (UI, HTTP, MCP, A2A, CLI, or Agent Teams).
2. When a draft post is ready for publication, call `request-human-review` with `post_id` (and optional `review_revision`).
3. Surface the returned `review_revision`, `digest`, and server-keyed `opaque_approval_id` to the human reviewer so they approve the exact inspected revision.
4. If the post caption, media, or digested metadata changes after review is requested, re-run `request-human-review` to bind a fresh digest.
