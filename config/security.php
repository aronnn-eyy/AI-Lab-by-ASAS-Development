<?php
// Security settings. The defaults are the safe ones: change them only if you know why.

// Encrypt documents (prompts, AI replies, chat) in MySQL and pictures/video on disk with AES-256-GCM.
// Leave this on. If it is off, new data is stored as plain text.
const SECURITY_ENCRYPT = true;

// Host names allowed to open the app. localhost, IP addresses and *.local always work.
// Add your domain if you host AI Lab online, for example ['lab.example.com']. Also settable with AI_LAB_ALLOWED_HOSTS.
const SECURITY_ALLOWED_HOSTS = [];

// Optional unlock page. Empty = no password. Create a hash with:  php bin/ailab.php hash-password
// Strongly recommended when the app is reachable from other devices or from the internet. Also settable with AI_LAB_ACCESS_HASH.
const SECURITY_ACCESS_PASSWORD_HASH = '';

// Sign the session out after this many idle seconds (default 8 hours).
const SECURITY_SESSION_IDLE = 28800;

// Requests per minute per client address. Heavy actions (runs, images, chat) have their own lower limits.
const SECURITY_RATE_API_PER_MIN = 600;
