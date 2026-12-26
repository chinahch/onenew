<?php
namespace App\Onenew;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AdminRenewalController extends Controller
{
    public function index(Request $request)
    {
        $status = trim((string) $request->input('status', 'pending_review'));
        $search = trim((string) $request->input('search', ''));
        $perPage = max(1, min(50, (int) $request->input('per_page', 15)));

        $query = DB::table('onenew_ai_renewals as r')
            ->leftJoin('v2_user as u', 'u.id', '=', 'r.user_id')
            ->leftJoin('v2_plan as p', 'p.id', '=', 'u.plan_id')
            ->select([
                'r.id', 'r.user_id', 'r.plan_id', 'r.trade_no', 'r.payment_time_beijing',
                'r.amount_cents', 'r.expected_amount_cents', 'r.period_price_cents', 'r.discount_code',
                'r.discount_amount_cents', 'r.channel', 'r.transaction_id',
                'r.period', 'r.months', 'r.status', 'r.ai_summary',
                'r.mismatch_reason', 'r.created_at',
                'u.email',
                'r.plan_name as snapshot_plan_name',
                'p.name as current_plan_name',
                DB::raw('COALESCE(r.plan_name, p.name) as plan_name'),
            ])
            ->orderByDesc('r.id');

        if ($status !== '') {
            $query->where('r.status', $status);
        }
        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($q) use ($like) {
                $q->where('u.email', 'like', $like)
                    ->orWhere('r.transaction_id', 'like', $like)
                    ->orWhere('r.trade_no', 'like', $like);
            });
        }

        $page = $query->paginate($perPage);
        $items = collect($page->items())->map(function ($r) {
            return [
                'id' => (int) $r->id,
                'user_id' => (int) $r->user_id,
                'plan_id' => $r->plan_id !== null ? (int) $r->plan_id : null,
                'email' => (string) ($r->email ?? ''),
                'plan_name' => (string) ($r->plan_name ?? ''),
                'snapshot_plan_name' => $r->snapshot_plan_name !== null ? (string) $r->snapshot_plan_name : null,
                'current_plan_name' => $r->current_plan_name !== null ? (string) $r->current_plan_name : null,
                'trade_no' => $r->trade_no,
                'payment_time_beijing' => (string) ($r->payment_time_beijing ?? ''),
                'amount_cents' => (int) ($r->amount_cents ?? 0),
                'expected_amount_cents' => $r->expected_amount_cents !== null ? (int) $r->expected_amount_cents : null,
                'period_price_cents' => $r->period_price_cents !== null ? (int) $r->period_price_cents : null,
                'discount_code' => $r->discount_code,
                'discount_amount_cents' => $r->discount_amount_cents !== null ? (int) $r->discount_amount_cents : null,
                'channel' => (string) ($r->channel ?? 'other'),
                'transaction_id' => $r->transaction_id,
                'period' => (string) ($r->period ?? ''),
                'period_label' => PortalData::period((string) ($r->period ?? ''))['period_label'],
                'months' => $r->months !== null ? (int) $r->months : null,
                'status' => (string) ($r->status ?? ''),
                'note' => $r->ai_summary,
                'mismatch_reason' => $r->mismatch_reason,
                'has_image' => is_file(AiRenewalService::receiptPath((int) $r->id)),
                'created_at' => (int) ($r->created_at ?? 0),
            ];
        })->all();

        return response()->json([
            'data' => $items,
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ])->header('Cache-Control', 'no-store');
    }

    public function image(int $id)
    {
        $path = AiRenewalService::receiptPath($id);
        abort_unless(is_file($path), 404, '暂无付款截图');
        $mimePath = $path . '.mime';
        $mime = is_file($mimePath) ? trim((string) file_get_contents($mimePath)) : 'image/png';
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            $mime = 'image/png';
        }
        return response()->file($path, [
            'Content-Type' => $mime,
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function review(Request $request, int $id)
    {
        $data = $request->validate([
            'approve' => 'required|boolean',
        ]);
        $result = app(AiRenewalService::class)->reviewPending($id, (bool) $data['approve'], (int) $request->user()->id);
        if (!($result['ok'] ?? false)) {
            return response()->json(['message' => (string) ($result['msg'] ?? '操作失败')], 422);
        }
        return response()->json([
            'ok' => true,
            'status' => $result['status'] ?? ($data['approve'] ? 'approved' : 'rejected'),
            'trade_no' => isset($result['order']) ? $result['order']->trade_no : null,
        ])->header('Cache-Control', 'no-store');
    }
}
