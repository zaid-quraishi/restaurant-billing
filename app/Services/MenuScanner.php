<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Reads a photo of a printed menu and returns structured categories + items.
 *
 * Drivers (config/menu_import.php):
 *   fake   - default. Returns a fixed sample menu so the import flow runs without
 *            any API key. Disabled in production.
 *   vision - a vision model: OpenRouter first, Mistral as the fallback when
 *            OpenRouter has no key or its request fails.
 *
 * The result is only a draft. Nothing is saved until the owner has reviewed it and
 * MenuImportController::commit() has validated what they send back.
 */
class MenuScanner
{
    private const MISTRAL_ENDPOINT = 'https://api.mistral.ai/v1/chat/completions';

    /** Attempts per OpenAI-compatible provider: the initial try plus one retry. */
    private const MAX_ATTEMPTS = 2;

    /** Delay before the retry attempt, in microseconds (~1.5s). */
    private const RETRY_DELAY_US = 1_500_000;

    private const PROMPT = <<<'TXT'
You are a menu-digitizing assistant for a restaurant POS. Read this menu image and extract every dish.

Return ONLY valid JSON (no markdown fences, no commentary) shaped exactly like:
{"categories":[{"name":"Starters","items":[{"name":"Paneer Tikka","price":250,"is_veg":true,"variations":[{"name":"Half","price":150},{"name":"Full","price":250}]}]}]}

Rules:
- Group items under their printed section/category headings. If a dish has no heading, put it under "Menu".
- price: the item's price as a plain number in rupees (no symbols, commas or "/-").
- If a dish lists multiple sizes/portions (Half/Full, Quarter/Half/Full, Small/Regular/Large), list each under "variations" with its price and set the item "price" to the smallest one. Otherwise omit "variations".
- is_veg: true for vegetarian (green mark), false for non-veg (red/brown mark). If unclear, true.
- Read every column and section. Do NOT invent items.
- Skip non-dish text: restaurant name, address, phone, GST/tax notes, taglines, decorative text.
TXT;

    /**
     * Scan one or more image data-URIs and merge the results.
     *
     * @param  string[]  $dataUris  e.g. "data:image/jpeg;base64,...."
     * @return array<int, array{name:string, items:array}>
     */
    public function scan(array $dataUris): array
    {
        $merged = [];   // lowercase category name => ['name' => ..., 'items' => [name(lower) => item]]

        foreach ($dataUris as $uri) {
            foreach ($this->scanOne($uri) as $cat) {
                $ck = mb_strtolower(trim($cat['name']));
                $merged[$ck] ??= ['name' => $cat['name'], 'items' => []];
                foreach ($cat['items'] as $item) {
                    $ik = mb_strtolower(trim($item['name']));
                    if ($ik !== '') {
                        $merged[$ck]['items'][$ik] ??= $item; // first occurrence wins
                    }
                }
            }
        }

        return array_values(array_map(
            fn ($c) => ['name' => $c['name'], 'items' => array_values($c['items'])],
            $merged,
        ));
    }

    /**
     * Scan a single image with the configured driver.
     *
     * @return array<int, array{name:string, items:array}>
     */
    private function scanOne(string $dataUri): array
    {
        if (config('menu_import.driver') === 'fake') {
            if (app()->isProduction()) {
                throw new RuntimeException('The fake menu scanner is disabled in production.');
            }

            return $this->normalize($this->decodeJson((string) file_get_contents(resource_path('data/sample-menu-scan.json'))));
        }

        $openRouterKey = config('services.openrouter.key');
        $mistralKey = config('services.mistral.key');

        if (! $openRouterKey && ! $mistralKey) {
            throw new RuntimeException('Menu scanning is not configured — set OPENROUTER_API_KEY or MISTRAL_API_KEY.');
        }

        $lastError = null;

        if ($openRouterKey) {
            try {
                return $this->normalize($this->decodeJson($this->scanViaOpenAiCompatible(
                    $dataUri,
                    config('services.openrouter.base_url'),
                    config('services.openrouter.vision_model'),
                    $openRouterKey,
                    timeout: 30,
                    extraHeaders: ['X-Title' => 'Billing Menu Import'],
                )));
            } catch (\Throwable $e) {
                // Falling back is routine (rate limits, transient provider
                // hiccups), not an operational error, so this stays at info
                // level to avoid spamming the error log.
                Log::info('OpenRouter menu scan failed, falling back to Mistral: '.$e->getMessage());
                $lastError = $e;
            }
        }

        if ($mistralKey) {
            try {
                return $this->normalize($this->decodeJson($this->scanViaMistral($dataUri)));
            } catch (\Throwable $e) {
                $lastError = $e;
            }
        }

        // Every configured provider was tried and failed — surface the last error.
        throw $lastError;
    }

    /**
     * POST an OpenAI-compatible chat-completions vision request and return the
     * raw model reply text. Retries once after ~1.5s on a connection failure,
     * HTTP 429 or any HTTP 5xx.
     */
    private function scanViaOpenAiCompatible(
        string $dataUri,
        string $baseUrl,
        string $model,
        string $key,
        int $timeout,
        array $extraHeaders = [],
    ): string {
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $isLastAttempt = $attempt === self::MAX_ATTEMPTS;

            try {
                $res = Http::withToken($key)
                    ->withHeaders($extraHeaders)
                    ->timeout($timeout)
                    ->post(rtrim($baseUrl, '/').'/chat/completions', [
                        'model' => $model,
                        'temperature' => 0,
                        'messages' => [[
                            'role' => 'user',
                            'content' => [
                                ['type' => 'text', 'text' => self::PROMPT],
                                ['type' => 'image_url', 'image_url' => ['url' => $dataUri]],
                            ],
                        ]],
                    ]);
            } catch (ConnectionException $e) {
                if ($isLastAttempt) {
                    throw new RuntimeException('Vision request failed (connection error).', 0, $e);
                }
                usleep(self::RETRY_DELAY_US);

                continue;
            }

            if ($res->successful()) {
                return (string) data_get($res->json(), 'choices.0.message.content', '');
            }

            $retryable = $res->status() === 429 || $res->status() >= 500;

            if ($retryable && ! $isLastAttempt) {
                usleep(self::RETRY_DELAY_US);

                continue;
            }

            throw new RuntimeException('Vision request failed ('.$res->status().').');
        }

        // Unreachable — the loop above always returns or throws.
        throw new RuntimeException('Vision request failed after retry.');
    }

    /** POST to Mistral's vision endpoint and return the raw model reply text. */
    private function scanViaMistral(string $dataUri): string
    {
        $res = Http::withToken(config('services.mistral.key'))->timeout(30)->post(self::MISTRAL_ENDPOINT, [
            'model' => config('services.mistral.vision_model'),
            'temperature' => 0,
            'messages' => [[
                'role' => 'user',
                'content' => [
                    ['type' => 'image_url', 'image_url' => $dataUri],
                    ['type' => 'text', 'text' => self::PROMPT],
                ],
            ]],
        ]);

        if (! $res->successful()) {
            throw new RuntimeException('Mistral request failed ('.$res->status().'). Check the API key and try again.');
        }

        return (string) data_get($res->json(), 'choices.0.message.content', '');
    }

    /** Pull the JSON object out of the model's reply, tolerating fences / stray text. */
    private function decodeJson(string $text): array
    {
        $text = preg_replace('/```(?:json)?/i', '', $text) ?? $text;
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end < $start) {
            throw new RuntimeException('Could not read the menu from that image — try a clearer, straight-on photo.');
        }
        $decoded = json_decode(substr($text, $start, $end - $start + 1), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function normalize(array $data): array
    {
        $out = [];
        foreach (data_get($data, 'categories', []) as $cat) {
            $items = [];
            foreach (data_get($cat, 'items', []) as $item) {
                $name = trim((string) data_get($item, 'name', ''));
                if ($name === '') {
                    continue;
                }
                $variations = [];
                foreach (data_get($item, 'variations', []) as $v) {
                    $vn = trim((string) data_get($v, 'name', ''));
                    if ($vn !== '') {
                        $variations[] = ['name' => $vn, 'price' => $this->num(data_get($v, 'price'))];
                    }
                }
                $items[] = [
                    'name' => $name,
                    'price' => $this->num(data_get($item, 'price')),
                    'is_veg' => (bool) data_get($item, 'is_veg', true),
                    'variations' => $variations,
                ];
            }
            $name = trim((string) data_get($cat, 'name', '')) ?: 'Menu';
            if ($items) {
                $out[] = ['name' => $name, 'items' => $items];
            }
        }

        return $out;
    }

    private function num(mixed $v): float
    {
        return round((float) preg_replace('/[^0-9.]/', '', (string) $v), 2);
    }
}
