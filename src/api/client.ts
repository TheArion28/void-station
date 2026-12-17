// Client de l'API VOID STATION. Même origine uniquement : cookie de session + jeton CSRF.
// Les réponses d'erreur contiennent des CODES (jamais de texte) : l'interface les traduit via src/i18n.

export type RelayState = 'broken' | 'repairing' | 'repaired'

export type StationState = {
  metal: number
  capacity: number
  relay: { state: RelayState; seconds_left: number; cost: number }
  // paused (0.1b-4) : lancé mais en veille, stock plein (DEC-087). Optionnel : absent des réponses antérieures à la 0.1b-4
  extractor: { active: boolean; rate_per_min: number; full: boolean; pending: number; shed: boolean; paused?: boolean }
  energy: {
    production: number
    demand: number
    margin: number
    lighting: boolean
    battery: { stored: number; max: number; percent: number }
    fault: { ongoing: boolean; ends_in: number }
  }
  already?: boolean
}

// Journal du joueur (0.1b-8B). Le serveur ne fournit que des types et des entiers : le texte est choisi par le front.
export type Priority = 'critical' | 'important' | 'info'
export type InboxItem = { id: number; kind: string; priority: Priority; params: number[]; at: number; read: boolean }
export type InboxData = { items: InboxItem[]; unread: number; mute_info: boolean }
export type ReturnReportData = {
  away_seconds: number
  metal: number
  relay_repaired: number
  faults: number
  faults_ended: number
  shed_minutes: number
  storage_full: number
  battery_percent: number
}
// until : borne fixée par le serveur, renvoyée telle quelle à l'acquittement
export type ReportResponse = { report: ReturnReportData | null; until: number }

export type SessionInfo = {
  authenticated: boolean
  username: string | null
  csrf: string
  registration_open: boolean
}

type Success<T> = { ok: true; status: number; data: T }
type Failure = { ok: false; status: number; error: string; errors?: Record<string, string> }
export type ApiResult<T> = Success<T> | Failure

let csrf = ''

/** Code d'erreur : celui du serveur s'il est exploitable, sinon déduit du statut HTTP. */
function codeFor(status: number, body: Record<string, unknown> | null): string {
  if (status === 419) return 'csrf_expired'
  const e = body && typeof body.error === 'string' ? body.error : ''
  if (/^[a-z_]{2,40}$/.test(e)) return e
  if (status === 401) return 'auth'
  if (status === 403) return 'forbidden'
  if (status === 429) return 'rate_limited'
  if (status >= 500) return 'server_error'
  return 'unknown'
}

async function send<T>(method: 'GET' | 'POST', path: string, body?: unknown): Promise<ApiResult<T>> {
  const headers: Record<string, string> = {
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
  }
  if (method === 'POST') {
    headers['Content-Type'] = 'application/json'
    headers['X-CSRF-Token'] = csrf
  }

  let res: Response
  try {
    res = await fetch(path, {
      method,
      headers,
      credentials: 'same-origin',
      cache: 'no-store',
      body: body === undefined ? undefined : JSON.stringify(body),
    })
  } catch {
    return { ok: false, status: 0, error: 'network' }
  }

  const json = (await res.json().catch(() => null)) as Record<string, unknown> | null
  if (res.ok && json !== null && json.ok !== false) {
    return { ok: true, status: res.status, data: json as T }
  }
  const errors =
    json !== null && typeof json.errors === 'object' && json.errors !== null
      ? (json.errors as Record<string, string>)
      : undefined
  return { ok: false, status: res.status, error: codeFor(res.status, json), errors }
}

/** Seule route qui crée une session : à n'appeler que lorsque l'on a besoin d'un jeton CSRF. */
async function fetchSession(): Promise<ApiResult<SessionInfo>> {
  const r = await send<SessionInfo>('GET', '/api/session')
  if (r.ok) csrf = r.data.csrf
  return r
}

async function post<T>(path: string, body?: unknown): Promise<ApiResult<T>> {
  if (csrf === '') await fetchSession()
  let r = await send<T>('POST', path, body ?? {})
  if (!r.ok && r.error === 'csrf_expired') {
    await fetchSession()
    r = await send<T>('POST', path, body ?? {})
  }
  return r
}

export const api = {
  session: fetchSession,
  station: () => send<StationState>('GET', '/api/station'),
  repair: () => post<StationState>('/api/station/repair'),
  extract: () => post<StationState>('/api/station/extract'),
  inbox: () => send<InboxData>('GET', '/api/inbox'),
  inboxRead: (ids: number[]) => post<InboxData>('/api/inbox/read', { ids }),
  inboxReadAll: () => post<InboxData>('/api/inbox/read', { all: true }),
  inboxMute: (mute: boolean) => post<InboxData>('/api/inbox/prefs', { mute_info: mute }),
  report: () => send<ReportResponse>('GET', '/api/report'),
  reportAck: (until: number) => post<{ acked: number }>('/api/report/ack', { until }),
  register: (username: string, email: string, password: string) =>
    post<{ message: string }>('/api/register', { username, email, password }),
  async login(identifier: string, password: string): Promise<ApiResult<Record<string, unknown>>> {
    const r = await post<Record<string, unknown>>('/api/login', { identifier, password })
    // Le serveur renouvelle le jeton CSRF à la connexion
    if (r.ok) await fetchSession()
    return r
  },
  async logout(): Promise<ApiResult<Record<string, unknown>>> {
    const r = await post<Record<string, unknown>>('/api/logout')
    csrf = ''
    return r
  },
  verifyEmail: (token: string) => post<Record<string, unknown>>('/api/verify-email', { token }),
  resendVerification: (email: string) => post<Record<string, unknown>>('/api/resend-verification', { email }),
  forgot: (email: string) => post<Record<string, unknown>>('/api/forgot', { email }),
  reset: (token: string, password: string) =>
    post<Record<string, unknown>>('/api/reset', { token, password }),
}
