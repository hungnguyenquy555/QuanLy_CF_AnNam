<?php

namespace App\Domains\System\Controllers;

use App\Domains\Shared\DomainController;
use App\Domains\System\Services\F10_Ai\EndOfDayBriefService;
use App\Domains\System\Services\F10_Ai\GeminiAssistantClient;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * F10 — End-of-day assistant (PR 3). Accessible to Owner, Manager and Accountant (reports.view);
 * cost, profit, balance and debt figures are restricted to Owner and Accountant.
 */
class F10_AiController extends DomainController
{
    public function __construct(
        private readonly EndOfDayBriefService $briefs,
    ) {}

    public function index(Request $request): View|JsonResponse
    {
        $user = $this->requireAccess();
        $data = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $date = isset($data['date'])
            ? CarbonImmutable::parse((string) $data['date'])
            : CarbonImmutable::now();
        $canViewCost = EndOfDayBriefService::canViewCost($user);
        $facts = $this->briefs->collectFacts($date, $user);
        $offlineBrief = $this->briefs->formatOfflineBrief($facts);
        $history = $this->briefs->recentInsights(15, $canViewCost);

        if ($request->expectsJson()) {
            return response()->json([
                'date' => $date->toDateString(),
                'gemini_enabled' => GeminiAssistantClient::enabled(),
                'gemini_model' => GeminiAssistantClient::model(),
                'can_view_cost' => $canViewCost,
                'facts' => $facts,
                'offline_brief' => $offlineBrief,
                'history' => $history->values(),
            ]);
        }

        return view('system.f10.index', [
            'date' => $date->toDateString(),
            'geminiEnabled' => GeminiAssistantClient::enabled(),
            'geminiModel' => GeminiAssistantClient::model(),
            'canViewCost' => $canViewCost,
            'facts' => $facts,
            'offlineBrief' => $offlineBrief,
            'history' => $history,
        ]);
    }

    public function generate(Request $request): RedirectResponse|JsonResponse
    {
        $user = $this->requireAccess();
        $data = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'mode' => ['nullable', 'in:auto,rules,gemini'],
            'question' => ['nullable', 'string', 'max:500'],
        ], [
            'date.date_format' => 'Ngày báo cáo phải có định dạng YYYY-MM-DD.',
            'question.max' => 'Câu hỏi tối đa 500 ký tự.',
        ]);

        $date = isset($data['date'])
            ? CarbonImmutable::parse((string) $data['date'])
            : CarbonImmutable::now();
        $mode = (string) ($data['mode'] ?? 'auto');
        $question = isset($data['question']) && trim((string) $data['question']) !== ''
            ? trim((string) $data['question'])
            : null;

        $result = $this->briefs->generate(
            $date,
            $user,
            useGemini: $mode !== 'rules',
            question: $question,
        );

        if ($request->expectsJson()) {
            return response()->json($result, 201);
        }

        $redirect = redirect()
            ->route('f10.index', ['date' => $date->toDateString()])
            ->with('f10_latest_output', $result['output'])
            ->with('f10_latest_source', $result['source']);

        if ($result['warning'] !== null) {
            return $redirect->with('warning', 'Đã tạo bản tin bằng quy tắc nội bộ (dự phòng). '.$result['warning']);
        }

        $label = $result['source'] === 'gemini' ? 'Gemini AI' : 'quy tắc nội bộ';

        return $redirect->with('success', 'Đã tạo và lưu bản tin cuối ngày bằng '.$label.'.');
    }

    private function requireAccess(): User
    {
        $user = Auth::guard('web')->user();
        abort_unless(
            $user instanceof User && (! isset($user->active) || $user->active) && EndOfDayBriefService::canView($user),
            403,
            'Chức năng Trợ lý cuối ngày chỉ dành cho Chủ quán, Quản lý hoặc Kế toán.'
        );

        return $user;
    }
}
