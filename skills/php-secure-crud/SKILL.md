---
id: php-secure-crud
name: PHP + MySQL CRUD (secure)
description: Complete, safe PHP and MySQL create-read-update-delete code for XAMPP
stages: backend
auto: true
priority: 7
triggers: php, mysql, mysqli, pdo, crud, xampp, database, admin panel, login system, inventory, records
requires: security-hardening
references: crud-checklist.md, file-layout.md
version: 1.0
group: Build
icon: database
---
Write complete, runnable PHP (no placeholders) using PDO with exceptions on, utf8mb4, and prepared statements for every query. Give the SQL to create each table with sensible types, primary keys, indexes and NOT NULL rules.
Structure: one db.php connection file, one handler per resource, and a tiny helper for JSON replies and input validation. Check the request method, validate and trim every field, escape output with htmlspecialchars, and return clear errors.
Add a CSRF token to every form or fetch that changes data, check ownership or role before update and delete, and hash passwords with password_hash.
Explain in 3 short lines where each file goes under htdocs and how to import the SQL in phpMyAdmin.
