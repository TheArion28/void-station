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
  // Événement d'instabilité (0.1b-8C) : simple résumé, JAMAIS la cible. Optionnel : absent des réponses antérieures à la 0.1b-8C.
  event?: { open: boolean; closes_in: number; effect_pending: boolean }
  // 0.2-7 : niveaux du stock. Tout vient du serveur (niveau, coût, durée) ; le client ne fait qu'afficher et demander.
  storage?: StorageState
}

export type StorageState = {
  tier: number
  tier_max: number
  // Prochain niveau proposé : null au niveau maximal ou pendant des travaux
  next_tier: number | null
  next_capacity: number | null
  upgrade_cost: number | null
  upgrade_seconds: number | null
  // Travaux en cours : null sans travaux
  works_tier: number | null
  works_capacity: number | null
  works_left: number
}

// Événement d'instabilité (0.1b-8C) : le serveur décide du coût, de la durée, de la cible cachée et du résultat.
// Le client n'envoie que la valeur essayée (entier de 1 à 7) ; les indices sont calculés par le serveur.
export type Hint = 'low' | 'high' | 'ok'
export type EventView = {
  id: number
  status: 'open' | 'succeeded' | 'failed'
  ends_in: number
  attempts_used: number
  attempts_max: number
  attempt_cost: number
  range_min: number
  range_max: number
  tries: { value: number; hint: Hint }[]
  outcome: 'success' | 'attempts' | 'timeout' | null
  effect: 'success' | 'failure' | null
  effect_pending: boolean
  bonus: number
  bonus_max: number
  // null tant que l'événement est ouvert : la cible n'est révélée qu'après la fin
  target: number | null
}
export type EventResponse = { event: EventView | null }
export type CalibrateResponse = {
  calibration: { attempt: number; hint: Hint; closed: boolean } | null
  event: EventView | null
  station: StationState
}

// Journal du joueur (0.1b-8B). Le serveur ne fournit que des types et des entiers : le texte est choisi par le front.
export type Priority = 'critical' | 'important' | 'info'
export type InboxItem = { id: number; kind: string; priority: Priority; params: number[]; at: number; read: boolean }
// max_id : la borne de la liste affichée (le serveur la donne) ; « tout marquer comme lu » la renvoie, jamais un « tout »
export type InboxData = { items: InboxItem[]; unread: number; mute_info: boolean; max_id: number }
export type ReturnReportData = {
  away_seconds: number
  metal: number
  relay_repaired: number
  faults: number
  faults_ended: number
  shed_minutes: number
  storage_full: number
  battery_percent: number
  // 0.1b-8C : résultats des événements (les essais de calibration n'en sont pas). Optionnels : rapports antérieurs.
  events_opened?: number
  events_succeeded?: number
  events_failed?: number
  // 0.2-7 : travaux du stock finis pendant l'absence. Optionnel : rapports antérieurs.
  storage_upgraded?: number
}
// until : borne fixée par le serveur, renvoyée telle quelle à l'acquittement
export type ReportResponse = { report: ReturnReportData | null; until: number }

// Guildes (0.2-1). Le serveur décide du coût, de la limite et des droits ; le client n'envoie qu'un nom et un mode, un pseudo
// ou des identifiants. Chaque action renvoie la vue complète : le front n'invente aucun état.
export type GuildMode = 'open' | 'invite' | 'request'
export type GuildRole = 'founder' | 'officer' | 'member'
export type GuildAction = 'invite' | 'answer' | 'cancel' | 'kick_member' | 'kick_officer' | 'set_role' | 'transfer' | 'set_mode' | 'install' | 'set_emblem'
export type GuildMember = { id: number; username: string; role: GuildRole; joined_at: number }
export type GuildPending = { id: number; kind: 'invite' | 'request'; username: string; expires_in: number }
export type GuildLogEntry = { action: string; actor: string | null; target: string | null; detail: string | null; at: number }
export type GuildOffer = { id: number; guild_id: number; guild_name: string; members: number; expires_in: number }
export type GuildInfo = {
  id: number
  name: string
  mode: GuildMode
  role: GuildRole
  members: GuildMember[]
  max_members: number
  pending: GuildPending[]
  log: GuildLogEntry[]
  can: GuildAction[]
  // 0.2-4 : guilde gelée par la modération du HQ : « can » est vide, seul « quitter » reste possible
  frozen: boolean
  // 0.2-5 : dissolution approuvée par la modération, en cours (le serveur la termine dans la minute) : aucune action possible
  dissolving: boolean
  // 0.2-5 : emblème collectif du catalogue (null tant qu'il n'est pas choisi) ; débloqué par la restauration du réacteur
  emblem: { symbol: number; color: number } | null
  emblem_unlocked: boolean
}
// CITADEL (0.2-2) : stock de la guilde et dons. Le client choisit le montant de SON don et un identifiant de requête ; le serveur
// décide du plafond journalier, de la capacité et du solde. null hors guilde.
export type CitadelView = {
  metal: number
  capacity: number
  daily_cap: number
  given_today: number
  can_give: number
  contributions: { username: string; total: number }[]
  recent: { username: string | null; amount: number; at: number }[]
}
// Événement de guilde (0.2-3) : objectif figé à l'ouverture par le serveur ; le client n'envoie aucun corps pour analyser ou installer.
export type GuildUnlock = 'emblem_reactor' | 'storage_bonus'
export type GuildEventView = {
  id?: number
  status: 'open' | 'succeeded' | 'failed' | null
  active_snapshot?: number
  effective_members?: number
  metal_target?: number
  analyses_target?: number
  analyses_done?: number
  my_analysis?: boolean
  expires_in?: number
  closed_at?: number | null
  unlocks: GuildUnlock[]
}
export type GuildView = {
  guild: GuildInfo | null
  citadel?: CitadelView | null
  event?: GuildEventView | null
  invites: GuildOffer[]
  requests: GuildOffer[]
  settings: { create_cost: number; max_members: number }
  // Présente seulement après une création : la station à jour (métal débité par le serveur)
  station?: StationState
  // 0.2-5 : présente seulement après le départ du dernier membre : métal versé et perdu (faute de place) par le partage
  dissolution?: { paid: number; lost: number } | null
}
export type GuildSummary = { id: number; name: string; mode: GuildMode; members: number }
export type GuildSearch = { guilds: GuildSummary[]; max_members: number }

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
  // 0.2-7 : aucun corps : le niveau visé, le coût et la durée sont décidés par le serveur
  storage: () => post<StationState>('/api/station/storage'),
  event: () => send<EventResponse>('GET', '/api/event'),
  calibrate: (value: number) => post<CalibrateResponse>('/api/event/calibrate', { value }),
  inbox: () => send<InboxData>('GET', '/api/inbox'),
  inboxRead: (ids: number[]) => post<InboxData>('/api/inbox/read', { ids }),
  inboxReadAll: (upto: number) => post<InboxData>('/api/inbox/read', { upto }),
  inboxMute: (mute: boolean) => post<InboxData>('/api/inbox/prefs', { mute_info: mute }),
  report: () => send<ReportResponse>('GET', '/api/report'),
  reportAck: (until: number) => post<{ acked: number }>('/api/report/ack', { until }),
  guild: () => send<GuildView>('GET', '/api/guild'),
  guildSearch: (q: string) => send<GuildSearch>('GET', '/api/guilds?q=' + encodeURIComponent(q)),
  guildCreate: (name: string, mode: GuildMode) => post<GuildView>('/api/guild/create', { name, mode }),
  guildJoin: (guildId: number) => post<GuildView>('/api/guild/join', { guild_id: guildId }),
  guildRequest: (guildId: number) => post<GuildView>('/api/guild/request', { guild_id: guildId }),
  guildInvite: (username: string) => post<GuildView>('/api/guild/invite', { username }),
  guildAnswer: (requestId: number, accept: boolean) => post<GuildView>('/api/guild/answer', { request_id: requestId, accept }),
  guildCancel: (requestId: number) => post<GuildView>('/api/guild/cancel', { request_id: requestId }),
  guildLeave: () => post<GuildView>('/api/guild/leave'),
  // 0.2-5 : deux numéros du catalogue, rien d'autre
  guildEmblem: (symbol: number, color: number) => post<GuildView>('/api/guild/emblem', { symbol, color }),
  guildKick: (userId: number) => post<GuildView>('/api/guild/kick', { user_id: userId }),
  guildRole: (userId: number, role: 'officer' | 'member') => post<GuildView>('/api/guild/role', { user_id: userId, role }),
  guildTransfer: (userId: number) => post<GuildView>('/api/guild/transfer', { user_id: userId }),
  guildMode: (mode: GuildMode) => post<GuildView>('/api/guild/mode', { mode }),
  guildAnalyze: () => post<GuildView>('/api/guild/event/analyze'),
  guildInstall: () => post<GuildView>('/api/guild/event/install'),
  guildDonate: (amount: number, donationId: string) => post<GuildView>('/api/guild/donate', { amount, donation_id: donationId }),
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
