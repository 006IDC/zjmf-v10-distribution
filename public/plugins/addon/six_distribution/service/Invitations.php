<?php

namespace addon\six_distribution\service;

use think\facade\Db;

final class Invitations
{
    private const COOKIE = 'six_distribution_basic_invite';

    public static function remember(string $code): void
    {
        if (!preg_match('/^[0-9a-f]{32}$/D', $code) || get_client_id(false) || !self::staff($code)) {
            return;
        }

        $expires = time() + 7 * 86400;
        $value = $code . '.' . $expires;
        self::setCookie($value . '.' . self::signature($value), $expires);
    }

    public static function bindNewClient(int $clientId): void
    {
        $cookie = request()->cookie(self::COOKIE);
        if (!$clientId || get_admin_id() || !is_string($cookie)
            || !preg_match('/^([0-9a-f]{32})\.([0-9]{10})\.([0-9a-f]{64})$/D', $cookie, $fields)) {
            return;
        }
        if ((int) $fields[2] < time() || !hash_equals(self::signature($fields[1] . '.' . $fields[2]), $fields[3])) {
            return;
        }

        Db::transaction(static function () use ($clientId, $fields) {
            $client = Db::name('client')->where('id', $clientId)->lock(true)->field('id,create_time')->find();
            if (!$client || (int) $client['create_time'] < time() - 300) {
                return;
            }
            $staff = self::staff($fields[1]);
            if (!$staff || Storage::table('owner')->where('client_id', $clientId)->lock(true)->find()) {
                return;
            }
            Storage::table('owner')->insert(['client_id' => $clientId, 'staff_id' => $staff, 'assigned_at' => time()]);
        });
        self::setCookie('', 1);
    }

    private static function staff(string $code): int
    {
        $staff = (int) Storage::table('staff')->where('invite_code', $code)->where('enabled', 1)->value('id');
        return (int) Db::name('admin')->where('id', $staff)->where('status', 1)->value('id');
    }

    private static function signature(string $value): string
    {
        return hash_hmac('sha256', self::COOKIE . ':' . $value, AUTHCODE);
    }

    private static function setCookie(string $value, int $expires): void
    {
        $options = ['path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => request()->isSsl()];
        cookie(self::COOKIE, $value === '' ? null : $value, $options + ['expire' => $expires - time()]);
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            setcookie(self::COOKIE, $value, $options + ['expires' => $expires]);
        }
    }
}
