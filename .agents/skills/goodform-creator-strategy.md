---
name: goodform-creator-strategy
description: Ground creator strategy recommendations in brand profile, Trend Desk health, and prospective learning memory.
triggers: [strategy, angle, campaign, trend, content, brain]
---

# Goodform Creator Strategy Skill

Before proposing content angles, hooks, or campaign plans:

1. Call `get-brand-profile` and verify the workspace's active brand voice, audience, and constraints.
2. Call `search-trends` and inspect `health_status`, `fetched_at`, and each source's `available_metrics`. Never fabricate view or like counts when `available_metrics` marks them `false` (for example, YouTube Atom feeds).
3. Call `get-learning-journal` with `prospective_only: true` so retrospective experiments never contaminate forward-looking strategy.
4. Cite concrete `evidence_ids` from the brief or trend snapshot for every recommended angle.
