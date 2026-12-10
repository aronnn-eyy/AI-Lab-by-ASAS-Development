---
id: accessibility
name: Accessibility
description: Pages that work with keyboards and screen readers
stages: frontend
default: off
auto: true
priority: 6
triggers: accessible, accessibility, a11y, screen reader, wcag, keyboard, contrast, disabled users
version: 1.0
group: Design
icon: universal-access
---
Build for accessibility (WCAG 2.2 AA): one h1 and a logical heading order, landmarks (header, nav, main, footer), a visible focus style, text contrast of at least 4.5:1, real buttons and links instead of clickable divs, a label for every form field, alt text on every meaningful image, aria-label on icon-only buttons, and prefers-reduced-motion respected for animations.
Everything must work with the keyboard alone, and touch targets must be at least 44 px.
