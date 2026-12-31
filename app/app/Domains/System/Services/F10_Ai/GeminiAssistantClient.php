<?php

namespace App\Domains\System\Services\F10_Ai;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Optional Gemini Interactions API client for F10 End-of-Day Assistant (PR 3).
 * Never sends customer PII and never computes money: it only comments on pre-verified facts.
 */
final class GeminiAssistantClient
{
    public static function enabled(): bool
    {
        return self::apiKey() !== '';
    }

    public static function model(): string
    {
        return trim((string) config('cafe.ai.gemini_model', 'gemini-3.6-flash')) ?: 'gemini-3.6-flash';
    }

    private static function apiKey(): string
    {
        return trim((string) config('cafe.ai.gemini_api_key', ''));
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array{ok: bool, text: string|null, error: string|null}
     */
    public function analyzeEndOfDay(array $facts, string $offlineBrief, ?string $question = null): array
    {
        if (! self::enabled()) {
            return ['ok' => false, 'text' => null, 'error' => 'Chưa cấu hình GEMINI_API_KEY.'];
        }

        $endpoint = trim((string) config('cafe.ai.gemini_endpoint', 'https://generativelanguage.googleapis.com/v1beta/interactions'));
        if ($endpoint === '') {
            return ['ok' => false, 'text' => null, 'error' => 'Thiếu địa chỉ Gemini API.'];
        }

        $prompt = $this->buildPrompt($facts, $offlineBrief, $question);

        try {
            $response = Http::withHeaders(['x-goog-api-key' => self::apiKey()])
                ->acceptJson()
                ->asJson()
                ->timeout(15)
                ->post($endpoint, [
                    'model' => self::model(),
                    'input' => [
                        'parts' => [
                            ['text' => $prompt],
                        ],
                    ],
                ]);

            if (! $response->successful()) {
                return ['ok' => false, 'text' => null, 'error' => 'Gemini trả về mã lỗi HTTP '.$response->status().'.'];
            }

            $text = $this->extractText($response->json());
            if ($text === null || trim($text) === '') {
                return ['ok' => false, 'text' => null, 'error' => 'Gemini không trả về nội dung văn bản.'];
            }

            return ['ok' => true, 'text' => trim($text), 'error' => null];
        } catch (Throwable $exception) {
            return ['ok' => false, 'text' => null, 'error' => 'Không kết nối được Gemini: '.mb_substr($exception->getMessage(), 0, 120)];
        }
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function buildPrompt(array $facts, string $offlineBrief, ?string $question): string
    {
        $lines = [
            'Bạn là trợ lý vận hành quán cà phê tại Việt Nam.',
            'Yêu cầu bắt buộc:',
            '- Trả lời ngắn gọn, dễ hiểu bằng tiếng Việt cho chủ quán (tối đa 8 gạch đầu dòng).',
            '- CHỈ dùng con số có trong dữ liệu JSON bên dưới. Tuyệt đối không tự bịa số liệu hay tự suy đoán giá vốn/lợi nhuận nếu trường "finance" không có mặt.',
            '- Kết thúc bằng đúng 3 việc cụ thể nên làm cho sáng mai (nhập hàng, kiểm ca, hoặc đẩy bán món).',
            '- Không nhắc đến tên kỹ thuật, JSON hay mã module.',
            '',
            'Bản tóm tắt nội bộ đã kiểm toán:',
            $offlineBrief,
            '',
            'Dữ liệu số liệu tổng hợp (không chứa thông tin cá nhân khách hàng):',
            (string) json_encode($facts, JSON_UNESCAPED_UNICODE),
        ];

        if ($question !== null && trim($question) !== '') {
            $lines[] = '';
            $lines[] = 'Câu hỏi của người quản lý: '.trim($question);
        }

        return implode("\n", $lines);
    }

    private function extractText(mixed $json): ?string
    {
        if (! is_array($json)) {
            return null;
        }

        if (isset($json['output_text']) && is_string($json['output_text']) && trim($json['output_text']) !== '') {
            return $json['output_text'];
        }

        if (isset($json['outputs']) && is_array($json['outputs'])) {
            $chunks = [];
            foreach ($json['outputs'] as $output) {
                if (! is_array($output)) {
                    continue;
                }
                if (isset($output['text']) && is_string($output['text'])) {
                    $chunks[] = $output['text'];
                } elseif (isset($output['content']['parts']) && is_array($output['content']['parts'])) {
                    foreach ($output['content']['parts'] as $part) {
                        if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                            $chunks[] = $part['text'];
                        }
                    }
                }
            }
            if ($chunks !== []) {
                return implode("\n", $chunks);
            }
        }

        if (isset($json['candidates'][0]['content']['parts']) && is_array($json['candidates'][0]['content']['parts'])) {
            $chunks = [];
            foreach ($json['candidates'][0]['content']['parts'] as $part) {
                if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                    $chunks[] = $part['text'];
                }
            }
            if ($chunks !== []) {
                return implode("\n", $chunks);
            }
        }

        return null;
    }
}
