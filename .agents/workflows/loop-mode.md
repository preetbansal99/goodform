# Loop Mode Pipeline (Goodform / Antigravity)

Downloaded from Google Drive (`loop-mode.md`, File ID `1rRS4ikcNLiO94TAKe3BjxLBJi91KlfLJ`) and adapted for Goodform coding tasks.

Every non-trivial engineering task follows this exact 5-phase pipeline:

## Phase 1: Intention Confirmation & Task Briefing (Gate 1)
- **Agents**: `brain-reader` & `orchestrator` / `planner`
- **Action**: Read project brain / repo context fresh. Generate the distilled Task Briefing and atomic Implementation Plan.

## Phase 2: UI Design Review (Gate 2 — UI Only)
- **Agent**: `design-agent`
- **Action**: Reviews design tokens, typography, visual hierarchy, anti-slop discipline, and layout aesthetics before frontend coding.

## Phase 3: Autonomous Implementation & QA Loop
- **Agents**: `dev-frontend`, `dev-backend`, `database-agent`, `auth-security`, `bug-hunter`, `test-writer`, `code-reviewer`
- **Action**:
  - Trace all callers and DB/type constraints before writing edits.
  - Implement minimal root-cause diffs (reusing existing repo utilities; no speculative abstractions).
  - Run tests, linters (`php -l`, `artisan agent-native:guard`), and type-checks (`vue-tsc --noEmit`).
  - Evaluate diffs for correctness, security, and regressions.

## Phase 4: Final Audit & Brain Update
- **Agents**: `final-auditor`, `system-monitor`, `brain-reader`
- **Action**:
  - Run full verification suite.
  - Verify no protected files or invariants (`PostApproval::digest()`, `agent-native:guard`) were broken.
  - Propose concise brain/doc updates.

## Phase 5: Git Confirmation Gate (Gate 3 — Mandatory, NEVER Skippable)
- **Action**: Present complete modified files list, diff summary, and verification evidence.
- **GATE**: HALT and wait for explicit user confirmation before executing `git add`, `git commit`, or `git push`.
