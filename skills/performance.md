---
id: performance
name: Fast pages
description: Small, quick pages: no blocking work, light images and lean JavaScript
stages: frontend
auto: true
priority: 3
triggers: fast, performance, speed, slow, lighthouse, core web vitals, optimize, optimise, lightweight
version: 1.0
group: Design
icon: speedometer2
---
Keep the first paint cheap: critical CSS inline, no render-blocking scripts (use defer), no layout shift (set width, height or aspect-ratio on media), and lazy-load anything below the fold.
Prefer CSS over JavaScript for effects, debounce scroll and resize handlers, use event delegation, and never run work in a loop that touches the DOM each time (build a fragment, insert once).
Use inline SVG for icons and simple art, system font stacks unless a font is required, and keep the single HTML file as small as the design allows.
