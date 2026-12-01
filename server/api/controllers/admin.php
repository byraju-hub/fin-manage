<?php
declare(strict_types=1);

// 재정 관리자: 역할, 개인별 헌금 열람 지정, 기록 보기.
// 재정 사용 허가·정지·재정 관리자(책임자) 지정은 통합 로그인(raju-auth) 관리 화면에서 한다.

const FM_DONOR_DEFAULT_ROLES = ['재정 담당', '재정위원장', '담임목사']; // 개인별 헌금 열람이 기본으로 켜지는 역할 (감사는 지정한 사람만)

function access_item(array $r, array $roles): array
{
    return [
        'id' => (int)$r['id'],
        'accountId' => isset($r['account_id']) ? (int)$r['account_id'] : null,
        'loginId' => $r['login_id'],
        'name' => $r['name'],
        'linked' => !empty($r['person_id']),
        'status' => $r['status'],
        'isAdmin' => (int)$r['is_admin'] === 1,
        'canViewDonors' => (int)$r['can_view_donors'] === 1,
        'roles' => $roles,
        'reason' => $r['reason'],
        'requestedAt' => substr((string)$r['requested_at'], 0, 16),
        'decidedAt' => $r['decided_at'] ? substr((string)$r['decided_at'], 0, 16) : null,
        'lastLoginAt' => $r['last_login_at'] ? substr((string)$r['last_login_at'], 0, 16) : null,
    ];
}

/** 통합 로그인의 지금 값(사용 허가·관리자·이름)을 재정 줄에 맞춘다. 허가가 없어진 사람은 정지로, 개인별 헌금 열람도 끈다. */
function access_sync(): void
{
    foreach (rows('SELECT * FROM ' . t('access') . ' WHERE account_id IS NOT NULL') as $r) {
        $acc = ra()->account((int)$r['account_id']);
        if (!$acc || !$acc['can_use']) {
            if ($r['status'] !== '정지' || (int)$r['can_view_donors'] || (int)$r['is_admin']) {
                q('UPDATE ' . t('access') . " SET status = '정지', can_view_donors = 0, is_admin = 0 WHERE id = ?", [$r['id']]);
            }
            continue;
        }
        $status = $acc['is_manager'] ? '사용' : $r['status'];
        if ($status === '정지') $status = val('SELECT 1 FROM ' . t('access_roles') . ' WHERE access_id = ?', [$r['id']]) ? '사용' : '신청 대기';
        $admin = $acc['is_manager'] ? 1 : 0;
        if ($acc['login_id'] !== $r['login_id'] || $acc['name'] !== $r['name'] || $status !== $r['status'] || $admin !== (int)$r['is_admin']) {
            q('UPDATE ' . t('access') . ' SET login_id = ?, name = ?, status = ?, is_admin = ? WHERE id = ?', [$acc['login_id'], $acc['name'], $status, $admin, $r['id']]);
        }
    }
}

route('GET', '/admin/access', function () {
    require_admin();
    if (!fm_demo_on()) access_sync();
    $roles = [];
    foreach (rows('SELECT access_id, role FROM ' . t('access_roles')) as $r) $roles[(int)$r['access_id']][] = $r['role'];
    $items = array_map(
        fn($r) => access_item($r, $roles[(int)$r['id']] ?? []),
        rows('SELECT * FROM ' . t('access') . " ORDER BY FIELD(status,'신청 대기','사용','정지'), requested_at DESC")
    );
    json_out(['items' => $items, 'roles' => FM_ROLES, 'donorRoles' => FM_DONOR_ROLES]);
});

/** 역할·개인별 헌금 열람을 한 번에 바꾼다. 저장하면 '사용'이 된다. 보내지 않은 값은 그대로 둔다. */
route('POST', '/admin/access/{id}', function (int $id) {
    $me = require_admin();
    require_reconfirm();
    $b = body();
    access_sync();
    $cur = row('SELECT * FROM ' . t('access') . ' WHERE id = ?', [$id]);
    if (!$cur) json_fail('not_found', '대상을 찾을 수 없습니다.', 404);
    if ($cur['status'] === '정지') json_fail('suspended', '통합 로그인에서 재정 사용 허가가 없는 사람이에요. 통합 로그인 관리 화면에서 먼저 허가해 주세요.', 409);
    $curRoles = array_column(rows('SELECT role FROM ' . t('access_roles') . ' WHERE access_id = ?', [$id]), 'role');

    $status = '사용';
    $roles = $curRoles;
    if (array_key_exists('roles', $b)) {
        if (!is_array($b['roles'])) json_fail('invalid', '역할 값이 올바르지 않습니다.', 422);
        $roles = [];
        foreach ($b['roles'] as $r) {
            if (!is_string($r) || !in_array($r, FM_ROLES, true)) json_fail('invalid', '알 수 없는 역할입니다.', 422);
            $roles[$r] = $r;
        }
        $roles = array_values($roles);
    }
    if (empty($cur['person_id']) && !(int)$cur['is_admin']) {
        json_fail('nolink', '통합 로그인 관리 화면에서 이 계정을 교적 교인과 연결한 뒤에 역할을 줄 수 있어요. (결재선은 교인 단위로 정합니다.)', 409);
    }

    // 개인별 헌금 열람: 보낸 값이 있으면 그 값, 없으면 이번에 처음 역할을 주는 경우에 한해 역할에 따른 기본값, 그 밖에는 그대로
    $view = (int)$cur['can_view_donors'];
    if (array_key_exists('canViewDonors', $b)) $view = (int)(bool)$b['canViewDonors'];
    elseif ($cur['status'] !== '사용') $view = array_intersect(FM_DONOR_DEFAULT_ROLES, $roles) ? 1 : 0;
    if (!array_intersect(FM_DONOR_ROLES, $roles)) {
        if ($view === 1 && array_key_exists('canViewDonors', $b)) json_fail('invalid', '개인별 헌금 열람은 재정 담당·재정위원장·담임목사·감사 역할에만 켤 수 있어요.', 422);
        $view = 0;
    }

    tx(function () use ($id, $cur, $curRoles, $status, $roles, $view, $me) {
        $decided = $status !== $cur['status'] ? ', decided_at = NOW(), decided_by = ' . (int)$me['access']['id'] : '';
        q('UPDATE ' . t('access') . " SET status = ?, can_view_donors = ? $decided WHERE id = ?", [$status, $view, $id]);
        q('DELETE FROM ' . t('access_roles') . ' WHERE access_id = ?', [$id]);
        foreach ($roles as $r) q('INSERT INTO ' . t('access_roles') . ' (access_id, role) VALUES (?,?)', [$id, $r]);

        $who = $cur['name'] . '(' . $cur['login_id'] . ')';
        if ($status !== $cur['status']) {
            audit('재정 사용 ' . $status, $who, $me);
            change_log('access', $id, 'status', $cur['status'], $status);
        }
        if (array_diff($roles, $curRoles) || array_diff($curRoles, $roles)) {
            audit('역할 변경', $who . ': ' . implode(',', $roles), $me);
            change_log('access', $id, 'roles', $curRoles, $roles);
        }
        if ($view !== (int)$cur['can_view_donors']) {
            audit($view ? '개인별 헌금 열람 지정' : '개인별 헌금 열람 해제', $who, $me);
            change_log('access', $id, 'can_view_donors', $cur['can_view_donors'], $view);
        }
    });
    json_out(null);
});

/** 접속·열람 기록. kind=donor 이면 개인별 헌금·주민번호 관련만 */
route('GET', '/admin/log', function () {
    require_admin();
    $donor = ($_GET['kind'] ?? '') === 'donor';
    $where = $donor ? " WHERE action LIKE '개인별%' OR action LIKE '주민번호%' OR action LIKE '헌금자%'" : '';
    $items = rows('SELECT at, who, action, target, ip FROM ' . t('access_log') . $where . ' ORDER BY id DESC LIMIT 100');
    json_out(['items' => array_map(fn($r) => ['at' => substr((string)$r['at'], 0, 16), 'who' => $r['who'], 'action' => $r['action'], 'target' => $r['target'], 'ip' => fm_demo_on() ? '(체험에서는 숨김)' : $r['ip']], $items)]);
});
