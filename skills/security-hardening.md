---
id: security-hardening
name: Security hardening
description: Backend code and reviews follow OWASP practices
stages: backend, security
default: off
auto: true
priority: 8
triggers: security, secure, hack, hacked, owasp, sql injection, xss, csrf, vulnerability, login, password, authentication, payment
version: 1.0
group: Review & fix
icon: shield-lock
---
Treat every input as hostile. Use prepared statements for all database access, validate and limit every field on the server, escape output for its context, protect state-changing requests with CSRF tokens, hash passwords with password_hash or the framework's equivalent, set secure session cookie flags, rate-limit login and public forms, return generic error messages, and never put secrets in code, logs or the frontend.
In a security review, rank findings by severity and give a concrete fix for each one.
