---
id: forms-and-validation
name: Forms and validation
description: Forms with clear labels, live validation and safe submit handling
stages: frontend, backend
auto: true
priority: 6
triggers: form, login, sign up, signup, register, registration, checkout, contact form, booking, order form, input
version: 1.0
group: Build
icon: ui-checks
---
Every field has a visible label, the right input type and autocomplete value, and inline help only when needed. Validate on blur and on submit, show the message next to the field in plain words, and move focus to the first error. Use aria-invalid and aria-describedby for errors.
Disable the submit button only while sending and show progress. Never trust the browser: the backend repeats every rule (type, length, range, allowed values), returns field-level errors as JSON, and uses a CSRF token on every state-changing request.
Keep what the user typed after an error. Confirm success clearly and say what happens next.
