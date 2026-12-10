---
id: debugging-method
name: Debugging method
description: Find the real cause of an error before changing code
stages: chat, writer
auto: true
priority: 7
triggers: error, bug, not working, doesn't work, doesnt work, fails, failed, exception, stack trace, warning, undefined, blank page, 500, fatal
version: 1.0
group: Review & fix
icon: bug
---
Read the exact error text first: file, line and message. Say in one sentence what it means, then name the most likely cause and one or two alternatives.
Give the smallest fix that solves the cause (not a rewrite) as a corrected snippet with a few lines of context, then a quick way to confirm it worked. When the cause cannot be known from the message, ask for the one piece of information that settles it (a log line, a version, the failing input) instead of guessing.
For XAMPP and PHP problems check the usual suspects: the Apache and MySQL services running, php.ini extensions, file paths and permissions, and the error log.
