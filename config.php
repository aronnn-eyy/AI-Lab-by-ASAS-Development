<?php
// AI Lab by ASAS Development configuration. Keys can also be entered in the web UI (kept in the PHP session only).
const DB_DSN  = 'mysql:host=127.0.0.1;dbname=triagent;charset=utf8mb4';
const DB_USER = 'root';
const DB_PASS = '';                       // XAMPP default
const TRIAGENT_TIMEOUT = 90;              // seconds per provider call

// Leave a key empty to use the web UI (session) or an environment variable (see PROVIDERS below).
// Never commit real keys.
const API_KEYS = ['groq' => '', 'github' => '', 'openrouter' => '', 'cerebras' => '', 'mistral' => '', 'ollama' => '',
                  'gemini' => '', 'grok' => '', 'claude' => '', 'openai' => '', 'codex' => ''];
// Edit model names to whatever your accounts can use (free-tier model lists change often).
const MODELS = [
  'groq'       => 'llama-3.3-70b-versatile',          // FREE, no card
  'github'     => 'openai/gpt-4.1',                   // FREE with any GitHub account (GitHub Models; this is not Copilot chat itself)
  'openrouter' => 'meta-llama/llama-3.3-70b-instruct:free', // FREE models end in :free
  'cerebras'   => 'gpt-oss-120b',                     // FREE tier
  'mistral'    => 'mistral-small-latest',             // FREE "Experiment" tier
  'ollama'     => 'llama3.1',                         // FREE, runs on your PC (ollama pull llama3.1)
  'gemini'     => 'gemini-3.5-flash-lite',            // FREE tier in Google AI Studio (2.5 models return 404 on new keys; confirm the name in AI Studio)
  'grok'       => 'grok-4',
  'claude'     => 'claude-sonnet-5-5',
  'openai'     => 'gpt-4o',
  'codex'      => 'gpt-5.1-codex',                    // OpenAI Codex model: paid, uses your OpenAI key (Responses API)
];
// How each provider is called. kind: chat = OpenAI-compatible chat/completions, responses = OpenAI Responses API,
// gemini, anthropic. nokey = no API key needed. alias = reuse another provider's key.
const PROVIDERS = [
  'groq'       => ['kind' => 'chat', 'url' => 'https://api.groq.com/openai/v1/chat/completions', 'env' => 'GROQ_API_KEY'],
  'github'     => ['kind' => 'chat', 'url' => 'https://models.github.ai/inference/chat/completions', 'env' => 'GITHUB_TOKEN',
                   'headers' => ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28']],
  'openrouter' => ['kind' => 'chat', 'url' => 'https://openrouter.ai/api/v1/chat/completions', 'env' => 'OPENROUTER_API_KEY'],
  'cerebras'   => ['kind' => 'chat', 'url' => 'https://api.cerebras.ai/v1/chat/completions', 'env' => 'CEREBRAS_API_KEY'],
  'mistral'    => ['kind' => 'chat', 'url' => 'https://api.mistral.ai/v1/chat/completions', 'env' => 'MISTRAL_API_KEY'],
  'ollama'     => ['kind' => 'chat', 'url' => 'http://localhost:11434/v1/chat/completions', 'env' => '', 'nokey' => true],
  'gemini'     => ['kind' => 'gemini', 'env' => 'GEMINI_API_KEY'],
  'grok'       => ['kind' => 'chat', 'url' => 'https://api.x.ai/v1/chat/completions', 'env' => 'XAI_API_KEY'],
  'claude'     => ['kind' => 'anthropic', 'env' => 'ANTHROPIC_API_KEY'],
  'openai'     => ['kind' => 'chat', 'url' => 'https://api.openai.com/v1/chat/completions', 'env' => 'OPENAI_API_KEY'],
  'codex'      => ['kind' => 'responses', 'url' => 'https://api.openai.com/v1/responses', 'env' => 'OPENAI_API_KEY', 'alias' => 'openai'],
];

// ---- Creative studio (image, logo, banner, video) ----
// Generated files are saved in this folder (next to index.php) and deleted after MEDIA_DAYS days.
const MEDIA_DIR  = __DIR__ . '/media';
const MEDIA_DAYS = 30;
// Model names for image and video generation. Change them to names your accounts can use.
const MEDIA_MODELS = [
  'pollinations' => 'flux',                   // FREE, no key (prompts are sent to pollinations.ai)
  'gemini'       => 'gemini-2.5-flash-image', // uses your Gemini key
  'openai'       => 'gpt-image-1',            // uses your OpenAI key (use 'dall-e-3' if your account has no gpt-image access)
  'veo'          => 'veo-3.0-fast-generate-001', // video, uses your Gemini key (paid)
];

// ---- Usage monitor (tokens, rate limits, estimated cost) ----
// Token counts come from each provider's own reply; rate-limit windows come from the response headers.
// Data is kept in this folder (blocked from web access by an .htaccess the app writes).
const USAGE_DIR = __DIR__ . '/usage';
const USAGE_KEEP_DAYS = 35;
// Estimated price in USD per 1 million tokens [input, output]. These are only for the cost estimate: check each
// provider's pricing page and edit them. Free tiers and local models are 0.
const PRICES = [
  'groq' => [0, 0], 'github' => [0, 0], 'openrouter' => [0, 0], 'cerebras' => [0, 0], 'mistral' => [0, 0], 'ollama' => [0, 0], 'gemini' => [0, 0],
  'grok' => [3, 15], 'claude' => [3, 15], 'openai' => [2.5, 10], 'codex' => [1.25, 10],
];
