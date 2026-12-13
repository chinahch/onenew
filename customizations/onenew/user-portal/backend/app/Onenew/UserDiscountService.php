<?php
namespace App\Onenew;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class UserDiscountService
{
    public const TABLE = 'onenew_user_discounts';

    public static function normalizeCode(string $code): string
    {
        return strtoupper(trim($code));
    }

    public static function generateCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $suffix = '';
            for ($i = 0; $i < 8; $i++) {
                $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $code = 'WS-' . $suffix;
            if (!DB::table(self::TABLE)->where('code', $code)->exists()) {
                return $code;
            }
        }
        return 'WS-' . strtoupper(bin2hex(random_bytes(5)));
    }

    public function create(
        int $userId,
        string $type,
        int $value,
        ?int $expiresDays,
        ?string $customCode,
        ?string $remark,
        ?int $adminId
    ): array {
        $user = User::find($userId);
        abort_unless($user !== null, 404, '指定用户不存在');

        abort_unless(in_array($type, ['percent', 'amount'], true), 422, '不支持的折扣类型');
        if ($type === 'percent') {
            abort_unless($value >= 1 && $value <= 99, 422, '比例折扣需在 1% 到 99% 之间');
        } else {
            abort_unless($value >= 1 && $value <= 10000000, 422, '固定减免金额无效');
        }

        $code = $customCode !== null && trim($customCode) !== ''
            ? self::normalizeCode($customCode)
            : self::generateCode();
        abort_unless(preg_match('/^[A-Z0-9][A-Z0-9_-]{3,31}$/', $code) === 1, 422, '折扣码需为 4–32 位字母、数字、连字符或下划线');
        abort_if(DB::table(self::TABLE)->where('code', $code)->exists(), 409, '该折扣码已存在，请更换');

        $now = time();
        $expiresAt = ($expiresDays !== null && $expiresDays > 0)
            ? $now + ($expiresDays * 86400)
            : null;
        $cleanRemark = $remark !== null ? mb_substr(trim($remark), 0, 120) : null;
        if ($cleanRemark === '') {
            $cleanRemark = null;
        }

        $id = (int) DB::table(self::TABLE)->insertGetId([
            'user_id' => $userId,
            'code' => $code,
            'type' => $type,
            'value' => $value,
            'status' => 'unused',
            'expires_at' => $expiresAt,
            'remark' => $cleanRemark,
            'created_by' => $adminId,
            'created_at' => $now,
        ]);

        return $this->formatRow(DB::table(self::TABLE)->where('id', $id)->first());
    }

    public function listForUser(int $userId): array
    {
        return DB::table(self::TABLE)
            ->where('user_id', $userId)
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn($row) => $this->formatRow($row))
            ->values()
            ->all();
    }

    public function revoke(int $id): array
    {
        return DB::transaction(function () use ($id) {
            $row = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();
            abort_unless($row !== null, 404, '折扣码不存在');
            abort_unless($row->status === 'unused', 409, '仅未使用的折扣码可作废');
            DB::table(self::TABLE)->where('id', $id)->update(['status' => 'revoked']);
            return $this->formatRow(DB::table(self::TABLE)->where('id', $id)->first());
        }, 3);
    }

    public function validateForUser(User $user, string $rawCode, int $basePriceCents, bool $lockForUpdate = false): array
    {
        $code = self::normalizeCode($rawCode);
        abort_unless($code !== '', 422, '请输入折扣码');

        $query = DB::table(self::TABLE)->where('code', $code);
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }
        $row = $query->first();

        abort_unless($row !== null, 422, '折扣码不存在，请核对后重试');
        abort_unless((int) $row->user_id === (int) $user->id, 422, '该折扣码仅限指定用户使用');
        abort_if($row->status === 'used', 422, '该一次性折扣码已使用，不可重复使用');
        abort_if($row->status === 'pending', 422, '该折扣码正在人工审核中，请等待审核结果');
        abort_if($row->status === 'revoked', 422, '该折扣码已作废');
        abort_if($row->expires_at !== null && (int) $row->expires_at < time(), 422, '该折扣码已过期');

        abort_unless($basePriceCents > 0, 422, '续期原价无效');

        if ($row->type === 'percent') {
            $discountCents = (int) round($basePriceCents * ((int) $row->value / 100));
            $label = '减 ' . (int) $row->value . '%';
        } else {
            $discountCents = (int) $row->value;
            $label = '减 ¥' . number_format(((int) $row->value) / 100, 2, '.', '');
        }

        // Keep final payable amount at least 1 cent for payment receipt verification.
        if ($discountCents >= $basePriceCents) {
            $discountCents = max(0, $basePriceCents - 1);
        }
        $finalCents = max(1, $basePriceCents - $discountCents);

        return [
            'id' => (int) $row->id,
            'code' => (string) $row->code,
            'type' => (string) $row->type,
            'value' => (int) $row->value,
            'label' => $label,
            'base_cents' => $basePriceCents,
            'discount_cents' => $discountCents,
            'final_cents' => $finalCents,
            'expires_at' => $row->expires_at !== null ? PortalData::iso((int) $row->expires_at) : null,
        ];
    }

    public function formatRow(object $row): array
    {
        $effectiveStatus = (string) $row->status;
        if ($effectiveStatus === 'unused' && $row->expires_at !== null && (int) $row->expires_at < time()) {
            $effectiveStatus = 'expired';
        }
        $label = $row->type === 'percent'
            ? ('减 ' . (int) $row->value . '%')
            : ('减 ¥' . number_format(((int) $row->value) / 100, 2, '.', ''));

        return [
            'id' => (int) $row->id,
            'user_id' => (int) $row->user_id,
            'code' => (string) $row->code,
            'type' => (string) $row->type,
            'value' => (int) $row->value,
            'label' => $label,
            'status' => $effectiveStatus,
            'expires_at' => $row->expires_at !== null ? PortalData::iso((int) $row->expires_at) : null,
            'used_at' => $row->used_at !== null ? PortalData::iso((int) $row->used_at) : null,
            'used_trade_no' => $row->used_trade_no,
            'remark' => $row->remark,
            'created_at' => PortalData::iso((int) $row->created_at),
        ];
    }
}
