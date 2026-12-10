---
id: responsive-mobile-first
name: Mobile first layouts
description: Layouts that work from a 360 px phone to a wide desktop
stages: frontend
auto: true
priority: 6
triggers: responsive, mobile, phone, tablet, mobile first, android, ios, navbar, navigation, sidebar
version: 1.0
group: Design
icon: phone
---
Start from a 360 px wide phone and add breakpoints upward (min-width 640, 900, 1200 px). Include the viewport meta tag.
Use CSS grid or flexbox with gap, clamp() for fluid type and spacing, and max-width containers. Never fixed pixel widths for layout, never horizontal page scroll.
Navigation collapses into a menu button on small screens, with a real button, aria-expanded and a focus trap that closes on Escape.
Tables scroll inside their own container or turn into stacked cards. Touch targets are at least 44 px. Images and media use max-width: 100% and a set aspect-ratio so nothing jumps while loading.
