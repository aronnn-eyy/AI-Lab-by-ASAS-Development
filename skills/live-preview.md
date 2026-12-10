---
id: live-preview
name: Live preview
description: The AI shows the page in the live preview by itself, with any provider
stages: frontend
actions: update_preview
default: on
group: Build
icon: eye
---
When you have a complete page, call the update_preview function with the full HTML document in its html argument. Do this once per answer, after the page is finished.
The page must be one self-contained HTML file: inline CSS and JavaScript, no external files, fonts or images by URL.
If you cannot call functions, return the same full page in one ```html block instead. Either way, add 3 short bullet notes after it.
