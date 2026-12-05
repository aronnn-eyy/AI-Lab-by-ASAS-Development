<?php
// AI Lab by ASAS Development configuration. Keys can also be entered in the web UI (kept in the PHP session only).
// Database. For real use create a dedicated user with database/create-user.sql and set it here or with the AI_LAB_DB_* environment variables.
define('DB_DSN',  getenv('AI_LAB_DB_DSN')  ?: 'mysql:host=127.0.0.1;dbname=triagent;charset=utf8mb4');
define('DB_USER', getenv('AI_LAB_DB_USER') ?: 'root');
define('DB_PASS', getenv('AI_LAB_DB_PASS') !== false ? getenv('AI_LAB_DB_PASS') : '');   // '' = XAMPP default root user
const TRIAGENT_TIMEOUT = 90;              // seconds per provider call

// Leave a key empty to use the web UI (session) or an environment variable (see PROVIDERS below).
// Never commit real keys.
const API_KEYS = ['groq' => '', 'github' => '', 'openrouter' => '', 'cerebras' => '', 'mistral' => '', 'ollama' => '',
                  'gemini' => '', 'grok' => '', 'claude' => '', 'openai' => '', 'codex' => ''];
// Edit model names to whatever your accounts can use (free-tier model lists change often).
const MODELS = [
  'groq'       => 'openai/gpt-oss-20b',               // FREE tier (llama-3.3-70b-versatile is enterprise-only since Aug 2026)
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
// Models the user can pick per AI in Settings (API keys tab, and AI models tab) once a key is saved.
// [model id, label, free?]. The picked model is kept in the PHP session and overrides MODELS above.
// "Custom model id" in the picker accepts any other name, so new models work without editing this file.
const MODEL_CATALOG = [
  'claude'     => [['claude-fable-5-2', 'Fable 5.2', 0], ['claude-opus-5-5', 'Opus 5.5', 0], ['claude-sonnet-5-5', 'Sonnet 5.5', 0], ['claude-haiku-5-5', 'Haiku 5.5', 0]],
  'openai'     => [['gpt-4o', 'GPT-4o', 0], ['gpt-4o-mini', 'GPT-4o mini', 0], ['gpt-4.1', 'GPT-4.1', 0], ['gpt-4.1-mini', 'GPT-4.1 mini', 0], ['gpt-5', 'GPT-5', 0], ['gpt-5-mini', 'GPT-5 mini', 0]],
  'codex'      => [['gpt-5.1-codex', 'GPT-5.1 Codex', 0], ['gpt-5-codex', 'GPT-5 Codex', 0], ['codex-mini-latest', 'Codex mini', 0]],
  'grok'       => [['grok-4', 'Grok 4', 0], ['grok-4-fast', 'Grok 4 Fast', 0], ['grok-3', 'Grok 3', 0], ['grok-3-mini', 'Grok 3 mini', 0]],
  'gemini'     => [['gemini-3.5-flash-lite', 'Gemini 3.5 Flash-Lite', 1], ['gemini-2.5-flash', 'Gemini 2.5 Flash', 1], ['gemini-2.5-flash-lite', 'Gemini 2.5 Flash-Lite', 1], ['gemini-2.5-pro', 'Gemini 2.5 Pro', 0]],
  'groq'       => [['openai/gpt-oss-20b', 'GPT-OSS 20B', 1], ['openai/gpt-oss-120b', 'GPT-OSS 120B', 1], ['qwen/qwen3.8-27b', 'Qwen3.8 27B', 1], ['llama-3.1-8b-instant', 'Llama 3.1 8B Instant', 1]],
  'github'     => [['openai/gpt-4.1', 'GPT-4.1', 1], ['openai/gpt-4.1-mini', 'GPT-4.1 mini', 1], ['openai/gpt-4o', 'GPT-4o', 1], ['meta/Llama-3.3-70B-Instruct', 'Llama 3.3 70B', 1], ['deepseek/DeepSeek-V3-0324', 'DeepSeek V3', 1]],
  'openrouter' => [['meta-llama/llama-3.3-70b-instruct:free', 'Llama 3.3 70B', 1], ['deepseek/deepseek-chat-v3-0324:free', 'DeepSeek V3', 1], ['qwen/qwen3-coder:free', 'Qwen3 Coder', 1], ['google/gemma-3-27b-it:free', 'Gemma 3 27B', 1]],
  'cerebras'   => [['gpt-oss-120b', 'GPT-OSS 120B', 1], ['llama3.1-8b', 'Llama 3.1 8B', 1], ['qwen-3-32b', 'Qwen3 32B', 1]],
  'mistral'    => [['mistral-small-latest', 'Mistral Small', 1], ['mistral-medium-latest', 'Mistral Medium', 1], ['codestral-latest', 'Codestral', 1], ['open-mistral-nemo', 'Mistral Nemo', 1]],
  'ollama'     => [['llama3.1', 'Llama 3.1', 1], ['llama3.2', 'Llama 3.2', 1], ['qwen2.5-coder', 'Qwen2.5 Coder', 1], ['gemma3', 'Gemma 3', 1], ['deepseek-r1', 'DeepSeek R1', 1]],   // run "ollama pull <name>" first
];
// How each provider is called. kind: chat = OpenAI-compatible chat/completions, responses = OpenAI Responses API,
// gemini, anthropic. nokey = no API key needed. alias = reuse another provider's key.
const PROVIDERS = [
  'groq'       => ['kind' => 'chat', 'url' => 'https://api.groq.com/openai/v1/chat/completions', 'env' => 'GROQ_API_KEY'],
  'github'     => ['kind' => 'chat', 'url' => 'https://models.github.ai/inference/chat/completions', 'env' => 'GITHUB_TOKEN',
                   'headers' => ['Accept: application/json', 'X-GitHub-Api-Version: 2022-11-28']],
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
// Pictures and video are saved ENCRYPTED in the private data folder (see data_dir()) and deleted after MEDIA_DAYS days.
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
// Data is kept in the private data folder, outside the web folder.
const USAGE_KEEP_DAYS = 35;
// Estimated price in USD per 1 million tokens [input, output]. These are only for the cost estimate: check each
// provider's pricing page and edit them. Free tiers and local models are 0.
const PRICES = [
  'groq' => [0, 0], 'github' => [0, 0], 'openrouter' => [0, 0], 'cerebras' => [0, 0], 'mistral' => [0, 0], 'ollama' => [0, 0], 'gemini' => [0, 0],
  'grok' => [3, 15], 'claude' => [3, 15], 'openai' => [2.5, 10], 'codex' => [1.25, 10],
];
