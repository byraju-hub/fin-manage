// 로그인 상태와 서버 호출. 로그인·계정·재정 사용 허가는 통합 로그인(raju-auth)이 맡고, 재정은 역할만 관리한다.
// 로그인이 필요하면 서버가 알려 준 raju-auth 주소로 보낸다.
import { hrefTo } from './paths';

export type AccountState = 'active' | 'pending' | 'suspended' | 'nolink';

export type Me = {
	state: AccountState;
	demo?: boolean;
	user: { loginId: string; name: string; personId: string | null };
	access: { status: string; isAdmin: boolean; roles: string[]; canViewDonors: boolean; requestedAt: string } | null;
};

type MePayload = { church: string; contact?: { phone: string; address: string; officer: string; email: string }; policyVersion?: string; ocrEnabled?: boolean; csrf: string; me: Me | null; links?: { cm: string; dm: string }; loginUrl?: string; authHome?: string; passwordUrl?: string };

export class ApiError extends Error {
	constructor(
		public code: string,
		message: string,
		public status: number,
		public url = ''
	) {
		super(message);
	}
}

class Auth {
	ready = $state(false);
	church = $state('');
	contact = $state({ phone: '', address: '', officer: '', email: '' });
	policyVersion = $state('');
	ocrEnabled = $state(false);
	me = $state<Me | null>(null);
	links = $state<{ cm: string; dm: string }>({ cm: '', dm: '' });
	loginUrl = '';
	authHome = $state('');
	passwordUrl = $state('');
	netError = $state('');
	notInstalled = $state(false);
	private csrf = '';

	/** 서버 호출. 성공하면 data 를, 실패하면 서버가 알려 준 메시지로 ApiError 를 던진다. */
	async api<T = unknown>(method: string, path: string, body?: unknown): Promise<T> {
		let res: Response;
		try {
			res = await fetch(hrefTo('/api/v1' + path), {
				method,
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', ...(method === 'GET' ? {} : { 'X-CSRF-Token': this.csrf }) },
				body: body === undefined ? undefined : JSON.stringify(body)
			});
		} catch {
			throw new ApiError('network', '서버에 연결하지 못했습니다. 인터넷 연결을 확인해 주세요.', 0);
		}
		let json: { ok: boolean; data?: T; error?: { code: string; message: string; url?: string } } | null = null;
		try {
			json = await res.json();
		} catch {
			/* 서버가 JSON 이 아닌 응답을 준 경우 (호스팅이 요청을 막았을 때 등) */
		}
		if (!json) throw new ApiError('bad_response', '서버 응답을 읽지 못했습니다. (' + res.status + ')', res.status);
		if (!json.ok) {
			// 로그인이 끝났거나 비밀번호를 다시 확인해야 하면(401 + 주소) 통합 로그인으로 보낸다
			if (res.status === 401 && json.error?.url) this.goLogin(json.error.url);
			throw new ApiError(json.error?.code ?? 'error', json.error?.message ?? '요청을 처리하지 못했습니다.', res.status, json.error?.url ?? '');
		}
		return json.data as T;
	}

	private apply(p: MePayload) {
		this.church = p.church ?? this.church;
		if (p.contact) this.contact = p.contact;
		if (p.policyVersion) this.policyVersion = p.policyVersion;
		this.ocrEnabled = !!p.ocrEnabled;
		this.csrf = p.csrf;
		this.me = p.me;
		if (p.links) this.links = p.links;
		if (p.loginUrl) this.loginUrl = p.loginUrl;
		if (p.authHome) this.authHome = p.authHome;
		if (p.passwordUrl) this.passwordUrl = p.passwordUrl;
	}

	/** 통합 로그인으로 보낸다. 로그인을 마치면 지금 보던 화면으로 돌아온다. demo 면 체험 계정 안내를 보여 준다. */
	goLogin(url = this.loginUrl, demo = false) {
		if (!url) return;
		this.me = null;
		const u = new URL(url, location.href);
		if (u.searchParams.has('return') && !demo) u.searchParams.set('return', location.pathname + location.search);
		if (demo) u.searchParams.set('demo', '1');
		location.assign(u.toString());
	}

	async init() {
		try {
			const st = await this.api<{ installed: boolean }>('GET', '/system/status');
			if (!st.installed) {
				this.notInstalled = true;
				return;
			}
			this.apply(await this.api<MePayload>('GET', '/auth/me'));
		} catch (e) {
			if (e instanceof ApiError && e.code === 'not_installed') this.notInstalled = true;
			else this.netError = e instanceof Error ? e.message : '서버에 연결하지 못했습니다.';
		} finally {
			this.ready = true;
		}
	}

	/** 재정에서 로그아웃하고, 통합 로그인에서도 로그아웃한다(모든 프로그램). */
	async logout() {
		let url = '';
		try {
			url = (await this.api<{ url: string }>('POST', '/auth/logout')).url;
		} catch {
			/* 이미 로그아웃된 경우 */
		}
		this.me = null;
		if (url) location.assign(url);
	}

	/** 로그인 상태와 새 CSRF 토큰을 다시 받는다 */
	async refresh() {
		this.apply(await this.api<MePayload>('GET', '/auth/me'));
	}

	/** 중요한 작업: 서버가 비밀번호 재확인을 요구하면 확인 창을 띄우고, 맞으면 한 번 더 시도한다 */
	reconfirmOpen = $state(false);
	private reconfirmDone: ((ok: boolean) => void) | null = null;
	async guard<T>(fn: () => Promise<T>): Promise<T> {
		try {
			return await fn();
		} catch (e) {
			if (e instanceof ApiError && e.code === 'reconfirm') {
				const ok = await new Promise<boolean>((res) => {
					this.reconfirmDone = res;
					this.reconfirmOpen = true;
				});
				if (ok) return await fn();
				throw new ApiError('cancelled', '비밀번호 확인을 취소했습니다.', 0);
			}
			throw e;
		}
	}
	/** 확인 창에서 호출: 비밀번호를 보내 맞으면 true, 틀리면 오류를 던져 창에 보여 준다. password 가 null 이면 취소 */
	async submitReconfirm(password: string | null) {
		if (password === null) {
			this.reconfirmOpen = false;
			this.reconfirmDone?.(false);
			return;
		}
		await this.api('POST', '/auth/reconfirm', { password });
		this.reconfirmOpen = false;
		this.reconfirmDone?.(true);
	}
}

export const auth = new Auth();
