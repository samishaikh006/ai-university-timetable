<?php
if (!defined('GEMINI_API_KEY')) {
    $geminiKey = getenv('GEMINI_API_KEY');
    define('GEMINI_API_KEY', $geminiKey !== false ? trim($geminiKey) : '');
}

/*
 * Primary model + fallbacks.
 * If a model is temporarily overloaded, chat.php automatically tries the next one.
 */
if (!defined('GEMINI_MODEL')) {
    define('GEMINI_MODEL', 'gemini-3.8-flash');
}

if (!defined('GEMINI_FALLBACK_MODELS')) {
    define('GEMINI_FALLBACK_MODELS', [
        'gemini-3.7-flash',
        'gemini-3.6-flash'
    ]);
}

if (!defined('GEMINI_API_URL')) {
    define('GEMINI_API_URL', 'https://generativelanguage.googleapis.com/v1beta/interactions');
}
