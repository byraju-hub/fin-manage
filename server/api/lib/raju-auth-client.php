<?php
// SPDX-License-Identifier: MIT
//
// raju-auth-client.php — raju-auth 통합 로그인 연결 파일 (연결 규칙 버전 3)
//
// Copyright (c) 2026 byraju-hub
//
// Permission is hereby granted, free of charge, to any person obtaining a copy of this software and associated
// documentation files (the "Software"), to deal in the Software without restriction, including without limitation
// the rights to use, copy, modify, merge, publish, distribute, sublicense, and/or sell copies of the Software, and to
// permit persons to whom the Software is furnished to do so, subject to the following conditions:
//
// The above copyright notice and this permission notice shall be included in all copies or substantial portions of
// the Software.
//
// THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE
// WARRANTIES OF MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE AUTHORS OR
// COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR
// OTHERWISE, ARISING FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.
//
// ---------------------------------------------------------------------------------------------------------------
// 각 raju 프로그램은 이 파일 하나를 자기 폴더에 복사해 넣고, 같은 DB 에 있는 raju-auth 의 표를 읽어 로그인을 확인한다.
// 사용법은 raju-auth 저장소의 docs/CONNECTING.md 에 있다. 요약:
//
//   $ra = new RajuAuthClient($pdo, ['app' => 'fm', 'prefix' => 'au_', 'auth_url' => '/auth']);
//
//   // 입장권을 받는 주소(등록한 callback_path)에서
//   $r = $ra->redeem($_GET['t'] ?? '');
//   if ($r['ok']) { session_regenerate_id(true); $_SESSION['raju_auth'] = $r['state']; header('Location: ' . $ra->safeReturn($_GET['r'] ?? '')); }
//
//   // 그 밖의 모든 요청에서
//   $r = $ra->check($_SESSION['raju_auth'] ?? null);
//   if (!$r['ok']) { header('Location: ' . $r['url']); exit; }   // API 라면 401 과 $r['url'] 을 돌려준다
//   $me = $r['account'];   // id, login_id, name, person_id, is_super, is_manager …
//
// 이 파일은 raju-auth 의 표를 읽기만 한다. 예외: 입장권 삭제(한 번만 쓰도록), 세션의 마지막 사용 시각 기록,
// 이 프로그램의 초대 링크 만들기·거두기와 초대 적용 표시, 비밀번호 확인의 틀린 횟수 기록과 확인 시각.
// ---------------------------------------------------------------------------------------------------------------

declare(strict_types=1);

final class RajuAuthClient
{
    /** 연결 규칙 버전. 표·열·판단 규칙이 바뀌면 올린다. raju-auth 의 meta.contract_version 과 비교한다. */
    public const CONTRACT = 3;
    /** 입장권 유효 시간(초) */
    public const TICKET_SECONDS = 30;

    private PDO $pdo;
    private string $p;
    private string $app;
    private string $authUrl;
    private ?array $appRow = null;
    private ?array $settings = null;

    /**
     * @param array{app: string, prefix?: string, auth_url?: string} $o
     *   app      : 이 프로그램의 이름표 (예: cm, fm, board)
     *   prefix   : raju-auth 표 앞글자 (기본 au_)
     *   auth_url : raju-auth 주소 (기본 /auth)
     */
    public function __construct(PDO $pdo, array $o)
    {
        $prefix = $o['prefix'] ?? 'au_';
        if (!preg_match('/^[a-z][a-z0-9]{0,14}_$/', $prefix)) throw new InvalidArgumentException('raju-auth: bad prefix');
        if (!preg_match('/^[a-z][a-z0-9_-]{0,19}$/', (string)($o['app'] ?? ''))) throw new InvalidArgumentException('raju-auth: bad app code');
        $this->pdo = $pdo;
        $this->p = $prefix;
        $this->app = $o['app'];
        $this->authUrl = rtrim((string)($o['auth_url'] ?? '/auth'), '/');
    }

    // ===== 주소 =====

    /** raju-auth 로그인으로 보내는 주소. 로그인 뒤 $return 으로 돌아온다. $level 은 이 작업에 필요한 보안 수준(0 = 프로그램 기본). */
    public function loginUrl(string $return = '', int $level = 0): string
    {
        return $this->authUrl . '/login?' . http_build_query(array_filter([
            'app' => $this->app, 'return' => $this->returnPath($return), 'level' => $level > 1 ? $level : null,
        ]));
    }

    /** 모든 프로그램에서 로그아웃하는 주소. 이 프로그램의 세션을 지운 뒤 여기로 보낸다. */
    public function logoutUrl(): string
    {
        return $this->authUrl . '/logout?app=' . rawurlencode($this->app);
    }

    /** 비밀번호를 바꾸는 주소 (임시 비밀번호로 들어온 경우 등) */
    public function passwordUrl(string $return = ''): string
    {
        return $this->authUrl . '/password?' . http_build_query(['app' => $this->app, 'return' => $this->returnPath($return)]);
    }

    /** raju-auth 첫 화면 (허락된 프로그램 목록, 내 정보) */
    public function homeUrl(): string
    {
        return $this->authUrl . '/';
    }

    /** 돌아갈 주소가 이 프로그램 안의 주소일 때만 그대로, 아니면 프로그램 첫 주소. */
    public function safeReturn(string $r): string
    {
        $base = (string)($this->app()['base_path'] ?? '/');
        return self::isSafePath($r) && str_starts_with($r, $base) ? $r : $base;
    }

    /**
     * 같은 사이트 안의 경로인가. // 로 시작하는 주소, 백슬래시, 제어 문자, http: 같은 주소,
     * 그리고 브라우저가 다른 폴더로 풀어 버리는 . 과 .. 조각(인코딩한 것 포함)은 거른다.
     */
    public static function isSafePath(string $p): bool
    {
        if ($p === '' || strlen($p) > 2000 || $p[0] !== '/' || str_starts_with($p, '//')) return false;
        if (preg_match('/[\\\\\x00-\x1f\x7f]/', $p) || preg_match('#^/[^/?]*:#', $p)) return false;
        $path = strtolower(explode('?', explode('#', $p, 2)[0], 2)[0]);
        if (preg_match('/%(2e|2f|5c|00)/', $path)) return false;
        return !preg_match('#(^|/)\.{1,2}(/|$)#', $path);
    }

    private function returnPath(string $r): string
    {
        if ($r === '') $r = (string)($_SERVER['REQUEST_URI'] ?? '');
        return $this->safeReturn($r);
    }

    // ===== 입장권 =====

    /**
     * raju-auth 가 보낸 1회용 입장권을 확인하고 지운다. 성공하면 ['ok' => true, 'state' => …, 'account' => …].
     * state 는 이 프로그램의 세션에 그대로 저장해 두고 check() 에 넘긴다. 실패 모양은 check() 와 같다.
     */
    public function redeem(string $ticket): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $ticket)) return $this->fail('login', '입장권이 올바르지 않습니다.');
        $own = !$this->pdo->inTransaction();
        if ($own) $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare("SELECT id, session_id, account_id FROM `{$this->p}tickets` WHERE token_hash = ? AND app_code = ? AND expires_at > NOW() FOR UPDATE");
            $st->execute([hash('sha256', $ticket), $this->app]);
            $t = $st->fetch(PDO::FETCH_ASSOC);
            if ($t) $this->pdo->prepare("DELETE FROM `{$this->p}tickets` WHERE id = ?")->execute([$t['id']]); // 한 번 쓰면 끝
            $this->pdo->exec("DELETE FROM `{$this->p}tickets` WHERE expires_at < (NOW() - INTERVAL 1 HOUR)");
            if ($own) $this->pdo->commit();
        } catch (Throwable $e) {
            if ($own && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
        if (!$t) return $this->fail('login', '입장권이 만료되었거나 이미 사용되었습니다. 다시 로그인해 주세요.');
        return $this->check(['sid' => (int)$t['session_id'], 'aid' => (int)$t['account_id'], 'app' => $this->app]);
    }

    // ===== 요청마다 확인 =====

    /**
     * 이 요청을 보낸 사람이 지금도 들어올 수 있는지 확인한다. 요청마다 부른다.
     * 성공: ['ok' => true, 'state' => …, 'account' => […]]
     * 실패: ['ok' => false, 'reason' => login|reauth|password|forbidden, 'url' => 보낼 주소, 'message' => 안내 글]
     *   login     : 로그인이 필요함 (로그아웃·정지·비밀번호 변경·만료 포함). 이 프로그램의 세션도 지운다.
     *   reauth    : 보안 수준이 모자람 (비밀번호 재확인). 세션은 그대로 두고 url 로 보낸다.
     *   password  : 비밀번호를 먼저 바꿔야 함
     *   forbidden : 이 프로그램의 사용 허가가 없음. 세션을 지우고 안내한다.
     * @param int $level 이 작업에 필요한 보안 수준 (0 = 프로그램 기본)
     * @param string $return 실패할 때 로그인 뒤 돌아올 주소 (빈 값 = 지금 주소)
     */
    public function check(?array $state, int $level = 0, string $return = ''): array
    {
        $sid = (int)($state['sid'] ?? 0);
        $aid = (int)($state['aid'] ?? 0);
        if ($sid <= 0 || $aid <= 0 || ($state['app'] ?? '') !== $this->app) return $this->fail('login', '로그인이 필요합니다.', $return);

        $app = $this->app();
        if (!$app) return $this->fail('forbidden', '이 프로그램이 raju-auth 에 등록되어 있지 않습니다.');
        $s = $this->settings();
        $st = $this->pdo->prepare(
            "SELECT s.id AS sid, s.remember,
                    (s.revoked_at IS NULL AND s.expires_at > NOW()) AS alive,
                    (s.reauth_at IS NOT NULL AND s.reauth_at >= NOW() - INTERVAL ? HOUR
                        AND s.l2_active_at IS NOT NULL AND s.l2_active_at >= NOW() - INTERVAL ? MINUTE) AS recent,
                    (s.last_seen_at < NOW() - INTERVAL 60 SECOND) AS seen_stale,
                    (s.l2_active_at IS NULL OR s.l2_active_at < NOW() - INTERVAL 60 SECOND) AS l2_stale,
                    a.id, a.login_id, a.name, a.phone, a.verified_email, a.status, a.member_status, a.person_id,
                    a.is_super, a.is_account_manager, a.must_change_password, a.is_demo,
                    g.status AS grant_status, g.is_manager
               FROM `{$this->p}sessions` s
               JOIN `{$this->p}accounts` a ON a.id = s.account_id
               LEFT JOIN `{$this->p}grants` g ON g.account_id = a.id AND g.app_code = ?
              WHERE s.id = ? AND s.account_id = ?"
        );
        $st->execute([(int)$s['level2_hours'], (int)$s['level2_idle_minutes'], $this->app, $sid, $aid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || !(int)$r['alive'] || $r['status'] !== 'active') return $this->fail('login', '로그인이 끝났습니다. 다시 로그인해 주세요.', $return);

        $access = self::decideAccess($r, $app, $r['grant_status'] === null ? null : ['status' => $r['grant_status'], 'is_manager' => $r['is_manager']]);
        if (!$access['allowed']) return $this->fail('forbidden', self::denyMessage($access['reason'], (string)$app['name']));

        if ((int)$r['must_change_password'] === 1) return $this->fail('password', '비밀번호를 먼저 바꿔 주세요.', $return);

        $need = max($level, (int)$app['required_level']);
        if ($need >= 2 && !(int)$r['recent']) return $this->fail('reauth', '보안을 위해 비밀번호를 다시 확인합니다.', $return, $need);

        // 마지막 사용 시각 (1분에 한 번만 쓴다). 로그인 유지를 고르지 않은 세션은 쓰는 동안 만료가 미뤄진다.
        if ((int)$r['seen_stale']) {
            $this->pdo->prepare("UPDATE `{$this->p}sessions` SET last_seen_at = NOW(),
                    expires_at = IF(remember = 0, GREATEST(expires_at, NOW() + INTERVAL ? HOUR), expires_at) WHERE id = ?")
                ->execute([(int)$s['session_idle_hours'], $sid]);
        }
        if ($need >= 2 && (int)$r['l2_stale']) {
            $this->pdo->prepare("UPDATE `{$this->p}sessions` SET l2_active_at = NOW() WHERE id = ?")->execute([$sid]);
        }

        return ['ok' => true, 'state' => ['sid' => $sid, 'aid' => $aid, 'app' => $this->app], 'account' => self::summary($r, $access['manager'])];
    }

    // ===== 비밀번호 확인 (결재 서명처럼, 하려는 일 바로 앞에서 본인인지 다시 확인할 때) =====

    /**
     * 지금 로그인한 사람의 raju-auth 비밀번호가 맞는지 확인한다. 비밀번호는 저장하거나 기록하지 않는다.
     * 틀린 횟수는 raju-auth 의 비밀번호 재확인과 함께 센다(같은 아이디 5번, 같은 IP 30번이면 15분 동안 막음).
     * @return string 'ok' 맞음 · 'wrong' 틀림 · 'throttled' 잠시 막음 · 'login' 로그인이 끝남
     */
    public function verifyPassword(?array $state, string $password): string
    {
        $sid = (int)($state['sid'] ?? 0);
        $aid = (int)($state['aid'] ?? 0);
        if ($sid <= 0 || $aid <= 0 || ($state['app'] ?? '') !== $this->app) return 'login';
        $st = $this->pdo->prepare("SELECT a.login_id, a.password_hash FROM `{$this->p}sessions` s JOIN `{$this->p}accounts` a ON a.id = s.account_id
            WHERE s.id = ? AND s.account_id = ? AND s.revoked_at IS NULL AND s.expires_at > NOW() AND a.status = 'active'");
        $st->execute([$sid, $aid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return 'login';
        $login = mb_strtolower((string)$r['login_id']);
        $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        foreach ([['login_id', $login, 5], ['ip', $ip, 30]] as [$col, $val, $max]) {
            $st = $this->pdo->prepare("SELECT COUNT(*) FROM `{$this->p}attempts` WHERE kind = 'reauth' AND $col = ? AND created_at > (NOW() - INTERVAL 15 MINUTE)");
            $st->execute([$val]);
            if ((int)$st->fetchColumn() >= $max) return 'throttled';
        }
        if ($password === '' || strlen($password) > 200 || !password_verify($password, (string)$r['password_hash'])) {
            $this->pdo->prepare("INSERT INTO `{$this->p}attempts` (kind, login_id, ip) VALUES ('reauth', ?, ?)")->execute([$login, $ip]);
            return 'wrong';
        }
        $this->pdo->prepare("DELETE FROM `{$this->p}attempts` WHERE kind = 'reauth' AND login_id = ?")->execute([$login]);
        $this->pdo->prepare("UPDATE `{$this->p}sessions` SET reauth_at = NOW(), reauth_method = 'password', l2_active_at = NOW() WHERE id = ?")->execute([$sid]);
        return 'ok';
    }

    // ===== 조회 =====

    /** 계정 번호들의 이름. 기록 화면에서 "누가 했는지"를 보여 줄 때. @return array<int, string> */
    public function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
        if (!$ids) return [];
        $st = $this->pdo->prepare("SELECT id, name FROM `{$this->p}accounts` WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['id']] = (string)$r['name'];
        return $out;
    }

    /** 계정 한 개의 요약 (비밀번호 관련 값은 넣지 않는다). 없으면 null. */
    public function account(int $id): ?array
    {
        $st = $this->pdo->prepare("SELECT a.*, g.status AS grant_status, g.is_manager FROM `{$this->p}accounts` a
            LEFT JOIN `{$this->p}grants` g ON g.account_id = a.id AND g.app_code = ? WHERE a.id = ?");
        $st->execute([$this->app, $id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        $app = $this->app();
        $access = $app ? self::decideAccess($r, $app, $r['grant_status'] === null ? null : ['status' => $r['grant_status'], 'is_manager' => $r['is_manager']]) : ['allowed' => false, 'manager' => false];
        return self::summary($r, $access['manager']) + ['status' => $r['status'], 'can_use' => $access['allowed']];
    }

    /** 이 프로그램의 등록 정보. 없으면 null. */
    public function app(): ?array
    {
        if ($this->appRow === null) {
            $st = $this->pdo->prepare("SELECT * FROM `{$this->p}apps` WHERE code = ?");
            $st->execute([$this->app]);
            $this->appRow = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        }
        return $this->appRow ?: null;
    }

    private function settings(): array
    {
        if ($this->settings === null) {
            $this->settings = ['level2_hours' => 8, 'level2_idle_minutes' => 30, 'session_idle_hours' => 12];
            $st = $this->pdo->query("SELECT k, v FROM `{$this->p}settings` WHERE k IN ('level2_hours','level2_idle_minutes','session_idle_hours')");
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $this->settings[$r['k']] = (int)json_decode($r['v']);
        }
        return $this->settings;
    }

    private function fail(string $reason, string $message, string $return = '', int $level = 0): array
    {
        $url = match ($reason) {
            'password' => $this->passwordUrl($return),
            'forbidden' => $this->homeUrl(),
            default => $this->loginUrl($return, $level),
        };
        return ['ok' => false, 'reason' => $reason, 'url' => $url, 'message' => $message];
    }

    // ===== 초대 링크 (이 프로그램의 책임자가 만든다) =====

    /**
     * 초대 링크를 만든다. 링크로 가입하거나 수락하면 교인 확인과 이 프로그램의 사용 허가가 함께 되고,
     * $payload(예: ['dept' => 3, 'role' => 'teacher'])는 pendingInvites() 로 이 프로그램에 전달된다.
     * @return array{id: int, url: string} url 은 사이트 안 경로(/auth/invite?t=…). 원문은 다시 볼 수 없다.
     */
    public function createInvite(int $creatorId, array $payload = [], int $days = 7, int $maxUses = 1, string $note = ''): array
    {
        $me = $this->account($creatorId);
        if (!$me || !$me['is_manager'] || $me['is_demo']) throw new RuntimeException('raju-auth: only managers of this app can create invites');
        $days = max(1, min(90, $days));
        $maxUses = max(1, min(500, $maxUses));
        $tok = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->pdo->prepare("INSERT INTO `{$this->p}invites` (token_hash, app_code, payload, note, created_by, expires_at, max_uses)
                VALUES (?, ?, ?, ?, ?, NOW() + INTERVAL $days DAY, ?)")
            ->execute([hash('sha256', $tok), $this->app, $payload ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null, mb_substr($note, 0, 100), $creatorId, $maxUses]);
        return ['id' => (int)$this->pdo->lastInsertId(), 'url' => $this->authUrl . '/invite?t=' . $tok];
    }

    /** 이 프로그램의 쓸 수 있는 초대 목록 (만료·거둔 것 제외) */
    public function invites(): array
    {
        $st = $this->pdo->prepare("SELECT id, payload, note, created_by, created_at, expires_at, max_uses, used_count FROM `{$this->p}invites`
            WHERE app_code = ? AND revoked_at IS NULL AND expires_at > NOW() AND used_count < max_uses ORDER BY id DESC");
        $st->execute([$this->app]);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'payload' => json_decode((string)$r['payload'], true) ?: [], 'note' => $r['note'],
            'created_by' => $r['created_by'] === null ? null : (int)$r['created_by'], 'created_at' => $r['created_at'], 'expires_at' => $r['expires_at'],
            'max_uses' => (int)$r['max_uses'], 'used_count' => (int)$r['used_count']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** 초대를 거둔다 (이 프로그램의 것만) */
    public function revokeInvite(int $id): bool
    {
        $st = $this->pdo->prepare("UPDATE `{$this->p}invites` SET revoked_at = NOW() WHERE id = ? AND app_code = ? AND revoked_at IS NULL");
        $st->execute([$id, $this->app]);
        return $st->rowCount() > 0;
    }

    /** 이 계정이 수락했지만 이 프로그램이 아직 적용하지 않은 초대. 적용한 뒤 markInviteApplied() 를 부른다. */
    public function pendingInvites(int $accountId): array
    {
        $st = $this->pdo->prepare("SELECT u.id, u.invite_id, u.payload, u.used_at, i.created_by FROM `{$this->p}invite_uses` u
            JOIN `{$this->p}invites` i ON i.id = u.invite_id WHERE u.account_id = ? AND u.app_code = ? AND u.applied_at IS NULL ORDER BY u.id");
        $st->execute([$accountId, $this->app]);
        return array_map(fn($r) => ['use_id' => (int)$r['id'], 'invite_id' => (int)$r['invite_id'], 'payload' => json_decode((string)$r['payload'], true) ?: [],
            'used_at' => $r['used_at'], 'created_by' => $r['created_by'] === null ? null : (int)$r['created_by']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    public function markInviteApplied(int $useId): void
    {
        $this->pdo->prepare("UPDATE `{$this->p}invite_uses` SET applied_at = NOW() WHERE id = ? AND app_code = ?")->execute([$useId, $this->app]);
    }

    // ===== 판단 규칙 (raju-auth 서버도 이 함수를 쓴다) =====

    /**
     * 이 계정이 이 프로그램에 들어갈 수 있는가.
     * 최고관리자는 모든 프로그램에 책임자로 들어간다. "가입 즉시 사용" 프로그램은 정지된 경우만 막는다.
     * "담당자 허가" 프로그램은 사용 허가와 교인 확인이 모두 있어야 한다.
     * @return array{allowed: bool, manager: bool, reason: string}
     */
    public static function decideAccess(array $account, array $app, ?array $grant): array
    {
        $deny = fn(string $why) => ['allowed' => false, 'manager' => false, 'reason' => $why];
        if (($account['status'] ?? '') !== 'active') return $deny('account_inactive');
        if (!(int)$app['enabled']) return $deny('app_disabled');
        // 체험 계정: 모든 프로그램에 들어가되 책임자는 아니다. 각 프로그램은 is_demo 를 보고 가짜 자료를 보여 준다.
        if ((int)($account['is_demo'] ?? 0) === 1) return ['allowed' => true, 'manager' => false, 'reason' => ''];
        if ((int)$account['is_super'] === 1) return ['allowed' => true, 'manager' => true, 'reason' => ''];
        $gs = $grant['status'] ?? null;
        $manager = $gs === 'active' && (int)($grant['is_manager'] ?? 0) === 1;
        if ($gs === 'suspended') return $deny('grant_suspended');
        if ($app['signup_mode'] === 'open') return ['allowed' => true, 'manager' => $manager, 'reason' => ''];
        if ($gs !== 'active') return $deny($gs === 'requested' ? 'grant_requested' : 'no_grant');
        if (($account['member_status'] ?? '') !== 'verified') return $deny('member_unverified');
        return ['allowed' => true, 'manager' => $manager, 'reason' => ''];
    }

    public static function denyMessage(string $reason, string $appName): string
    {
        return match ($reason) {
            'app_disabled' => "{$appName}은(는) 지금 사용하지 않도록 설정되어 있습니다.",
            'grant_suspended' => "{$appName} 사용이 정지되었습니다. 담당자에게 문의해 주세요.",
            'grant_requested' => "{$appName} 사용 신청을 담당자가 확인하고 있습니다.",
            'member_unverified' => "{$appName}은(는) 교인 확인을 마친 계정만 쓸 수 있습니다.",
            'account_inactive' => '사용할 수 없는 계정입니다.',
            default => "{$appName}을(를) 쓸 수 있는 허가가 없습니다. 담당자에게 사용을 신청해 주세요.",
        };
    }

    private static function summary(array $r, bool $manager): array
    {
        return [
            'id' => (int)$r['id'],
            'login_id' => (string)$r['login_id'],
            'name' => (string)$r['name'],
            'phone' => (string)($r['phone'] ?? ''),
            'email' => $r['verified_email'] ?? null, // 확인을 마친 이메일만
            'person_id' => $r['person_id'] === null || $r['person_id'] === '' ? null : (string)$r['person_id'], // 교적의 교인 번호(UUID)
            'member_verified' => ($r['member_status'] ?? '') === 'verified',
            'is_super' => (int)$r['is_super'] === 1 && (int)($r['is_demo'] ?? 0) !== 1,
            'is_account_manager' => (int)($r['is_account_manager'] ?? 0) === 1,
            'is_manager' => $manager,
            'is_demo' => (int)($r['is_demo'] ?? 0) === 1,
        ];
    }

    // ===== 설치 화면에서 쓰는 것 =====

    /**
     * 이 DB 에 raju-auth 가 설치되어 있는지, 연결 규칙 버전은 몇인지.
     * @return array{installed: bool, contract: int, version: string}
     */
    public static function detect(PDO $pdo, string $prefix = 'au_'): array
    {
        $none = ['installed' => false, 'contract' => 0, 'version' => ''];
        if (!preg_match('/^[a-z][a-z0-9]{0,14}_$/', $prefix)) return $none;
        try {
            $meta = [];
            foreach ($pdo->query("SELECT k, v FROM `{$prefix}meta` WHERE k IN ('contract_version','version')")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $meta[$r['k']] = json_decode($r['v'], true);
            }
            $pdo->query("SELECT 1 FROM `{$prefix}accounts` LIMIT 1");
            return ['installed' => true, 'contract' => (int)($meta['contract_version'] ?? 0), 'version' => (string)($meta['version'] ?? '')];
        } catch (Throwable) {
            return $none;
        }
    }

    /**
     * 이 프로그램을 raju-auth 프로그램 목록에 등록한다. 이미 있으면 이름·주소·버전만 바꾸고,
     * 관리 화면에서 정한 값(보안 수준, 가입 방식, 사용 여부)은 그대로 둔다.
     * @param array{code: string, name: string, base_path: string, callback_path: string, required_level?: int, signup_mode?: string, sort_order?: int, version?: string} $a
     */
    public static function register(PDO $pdo, string $prefix, array $a): void
    {
        if (!preg_match('/^[a-z][a-z0-9]{0,14}_$/', $prefix)) throw new InvalidArgumentException('raju-auth: bad prefix');
        if (!preg_match('/^[a-z][a-z0-9_-]{0,19}$/', (string)$a['code'])) throw new InvalidArgumentException('raju-auth: bad app code');
        if (!self::isSafePath($a['base_path']) || !str_ends_with($a['base_path'], '/')) throw new InvalidArgumentException('raju-auth: base_path must be a path ending with /');
        if (!self::isSafePath($a['callback_path'])) throw new InvalidArgumentException('raju-auth: bad callback_path');
        $level = max(1, min(3, (int)($a['required_level'] ?? 2)));
        $mode = ($a['signup_mode'] ?? 'approval') === 'open' ? 'open' : 'approval';
        $pdo->prepare("INSERT INTO `{$prefix}apps` (code, name, base_path, callback_path, required_level, signup_mode, sort_order, app_version)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE name = VALUES(name), base_path = VALUES(base_path), callback_path = VALUES(callback_path), app_version = VALUES(app_version)")
            ->execute([$a['code'], mb_substr((string)$a['name'], 0, 50), $a['base_path'], $a['callback_path'], $level, $mode, (int)($a['sort_order'] ?? 100), mb_substr((string)($a['version'] ?? ''), 0, 20)]);
    }
}
