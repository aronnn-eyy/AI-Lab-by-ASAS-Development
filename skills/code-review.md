---
id: code-review
name: Code review
description: Findings ranked by severity, each with a concrete fix
stages: chat, writer, security
auto: true
priority: 6
triggers: review, audit, check my code, code review, is this correct, what is wrong, improve this code, refactor, clean up
version: 1.0
group: Review & fix
icon: clipboard-check
---
Review in this order: correctness and bugs, security, data loss risks, performance, then readability. Quote the exact line or name the function for every finding.
Format each finding as: severity (critical, high, medium, low), what is wrong, why it matters in one sentence, and the corrected code. Skip style nitpicks unless they hide a bug.
Start with a one-line verdict. Finish with the three changes that would help most. If the code is fine, say so plainly instead of inventing problems.
