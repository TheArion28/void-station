// Simule l'API PHP (memes champs, memes codes, memes statuts, memes regles CSRF) pour tester le front.
type Json = Record<string, unknown>

export type MockEvent = {
  status: 'open' | 'succeeded' | 'failed'
  target: number // cachée : jamais renvoyée tant que l'événement est ouvert
  tries: number[]
  endsAt: number // instant (ms)
  outcome: 'success' | 'attempts' | 'timeout' | null
  effectPending: boolean
  bonus: number
}

export type Mock = {
  state: {
    csrf: string
    loggedIn: boolean
    username: string
    metal: number
    relay: 'broken' | 'repairing' | 'repaired'
    secondsLeft: number
    extractor: boolean
    batteryPercent: number
    faultEndsAt: number | null // instant (ms) de fin de la panne, null : aucune
    shed: boolean
    verifyToken: string
    calls: string[]
    // 0.1b-8B : journal du joueur (vide par défaut : les tests antérieurs ne voient aucune différence)
    report: Json | null
    until: number
    acked: number[]
    notifications: { id: number; kind: string; priority: 'critical' | 'important' | 'info'; params: number[]; at: number; read: boolean; text?: string }[]
    mute: boolean
    journalDown: boolean
    // 0.1b-8C : événement d'instabilité (null par défaut : les tests antérieurs ne voient aucune différence)
    event: MockEvent | null
    eventBodies: Json[]
    // 0.1b-8C-bis : corps reçus par POST /api/inbox/read (le serveur réel n'accepte que {ids} ou {upto})
    readBodies: Json[]
    // 0.2-1 : guilde. undefined : la route n'existe pas (404), comme avant 0.2-1 : les tests antérieurs ne voient rien.
    guild?: { view: Json; search: Json; next: Record<string, { status: number; body: Json }> }
    guildBodies: { path: string; body: Json }[]
    // 0.2-7 : niveaux du stock. undefined : pas de bloc « storage » dans les réponses (comme avant 0.2-7).
    storage?: { tier: number; worksTier: number | null; worksLeft: number }
    storageBodies: Json[]
  }
  fetch: typeof fetch
}

export function makeMock(): Mock {
  const state: Mock['state'] = {
    csrf: 'csrf-1', loggedIn: false, username: 'Dorian', metal: 40, relay: 'broken', secondsLeft: 0, extractor: false,
    batteryPercent: 33, faultEndsAt: null, shed: false, verifyToken: 'ab'.repeat(32), calls: [],
    report: null, until: 1797500000, acked: [], notifications: [], mute: false, journalDown: false,
    event: null, eventBodies: [], readBodies: [], guildBodies: [], storageBodies: [],
  }
  const hintOf = (v: number, target: number) => (v === target ? 'ok' : v < target ? 'low' : 'high')
  const eventView = (): Json | null => {
    const e = state.event
    if (e === null) return null
    const open = e.status === 'open'
    return {
      id: 7, status: e.status, ends_in: open ? Math.max(1, Math.ceil((e.endsAt - Date.now()) / 1000)) : 0,
      attempts_used: e.tries.length, attempts_max: 3, attempt_cost: 5, range_min: 1, range_max: 7,
      tries: e.tries.map((value) => ({ value, hint: hintOf(value, e.target) })),
      outcome: e.outcome, effect: open ? null : e.status === 'succeeded' ? 'success' : 'failure', effect_pending: e.effectPending,
      bonus: e.bonus, bonus_max: 10, target: open ? null : e.target,
    }
  }
  // Instantané comme le serveur : max_id est lu d'abord, la liste et le compteur ne regardent que id <= max_id
  const inbox = (extra: Json = {}): Json => {
    const max = state.notifications.reduce((m, n) => Math.max(m, n.id), 0)
    const visible = state.notifications.filter((n) => n.id <= max && (!state.mute || n.priority !== 'info'))
    return { ok: true, items: [...visible].sort((a, b) => b.at - a.at).slice(0, 30), unread: visible.filter((n) => !n.read).length, mute_info: state.mute, max_id: max, ...extra }
  }
  // Fin d'événement : le serveur crée la notification dans la même transaction que la fermeture
  const notifyEnd = (success: boolean, attempts: number) => {
    const id = state.notifications.reduce((m, n) => Math.max(m, n.id), 0) + 1
    state.notifications.push({
      id, kind: success ? 'event_succeeded' : 'event_failed', priority: success ? 'info' : 'important',
      params: [success ? attempts : 1, 0, 0, 0], at: Math.floor(Date.now() / 1000), read: false,
    })
  }
  const faultOn = () => state.faultEndsAt !== null && Date.now() < state.faultEndsAt
  // Mêmes valeurs que App\Game\StorageRules (le serveur décide ; le client ne les connaît pas)
  const CAP: Record<number, number> = { 1: 200, 2: 400, 3: 700, 4: 1000 }
  const UP: Record<number, [number, number]> = { 2: [150, 1800], 3: [350, 7200], 4: [650, 21600] }
  const storageView = (): Json | undefined => {
    const s = state.storage
    if (s === undefined) return undefined
    const next = s.worksTier === null && UP[s.tier + 1] ? s.tier + 1 : null
    return {
      tier: s.tier, tier_max: 4, next_tier: next, next_capacity: next ? CAP[next] : null,
      upgrade_cost: next ? UP[next][0] : null, upgrade_seconds: next ? UP[next][1] : null,
      works_tier: s.worksTier, works_capacity: s.worksTier ? CAP[s.worksTier] : null, works_left: s.worksTier ? s.worksLeft : 0,
    }
  }
  const station = (extra: Json = {}): Json => {
    const fault = faultOn()
    const shed = fault && state.extractor && state.shed
    const lighting = !fault || (!state.extractor && state.batteryPercent > 0)
    const demand = 13 + (state.extractor && !shed ? 12 : 0) + (lighting ? 3 : 0)
    const production = fault ? 15 : 30
    return {
      ok: true, metal: state.metal, capacity: CAP[state.storage?.tier ?? 1],
      relay: { state: state.relay, seconds_left: state.secondsLeft, cost: 20 },
      extractor: { active: state.extractor, rate_per_min: 2, full: false, pending: 0, shed },
      energy: {
        production, demand, margin: production - demand, lighting,
        battery: { stored: Math.round(state.batteryPercent * 18), max: 1800, percent: state.batteryPercent },
        fault: { ongoing: fault, ends_in: fault ? Math.max(1, Math.ceil(((state.faultEndsAt ?? 0) - Date.now()) / 1000)) : 0 },
      },
      ...(state.storage ? { storage: storageView() } : {}),
      event: { open: state.event?.status === 'open', closes_in: state.event?.status === 'open' ? Math.max(1, Math.ceil((state.event.endsAt - Date.now()) / 1000)) : 0, effect_pending: state.event?.effectPending ?? false },
      ...extra,
    }
  }
  const res = (status: number, body: Json) =>
    new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })

  const mockFetch = async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
    const path = String(input)
    const method = (init?.method ?? 'GET').toUpperCase()
    const h = new Headers(init?.headers)
    const body = init?.body ? (JSON.parse(String(init.body)) as Json) : {}
    state.calls.push(`${method} ${path}`)

    if (method === 'POST') {
      if (h.get('X-Requested-With') !== 'XMLHttpRequest') return res(419, { error: 'ajax-header' })
      if (h.get('X-CSRF-Token') !== state.csrf) return res(419, { error: 'Jeton de sécurité expiré ou invalide (token).' })
    }
    switch (`${method} ${path}`) {
      case 'GET /api/session':
        return res(200, { authenticated: state.loggedIn, username: state.loggedIn ? state.username : null, csrf: state.csrf, registration_open: true })
      case 'GET /api/station':
        return state.loggedIn ? res(200, station()) : res(401, { error: 'auth' })
      case 'POST /api/login':
        if (body.identifier === state.username && body.password === 'Un-Mot-De-Passe-Solide-42') {
          state.loggedIn = true
          state.csrf = 'csrf-2'
          return res(200, { ok: true })
        }
        return res(401, { ok: false, error: 'invalid_credentials' })
      case 'POST /api/logout':
        if (!state.loggedIn) return res(401, { error: 'auth' })
        state.loggedIn = false
        state.csrf = 'csrf-3'
        return res(200, { ok: true })
      case 'POST /api/station/repair':
        if (!state.loggedIn) return res(401, { error: 'auth' })
        if (state.relay !== 'broken') return res(200, station({ already: true }))
        if (state.metal < 20) return res(409, { ok: false, error: 'insufficient_funds' })
        state.metal -= 20
        state.relay = 'repairing'
        state.secondsLeft = 180
        return res(200, station({ already: false }))
      case 'POST /api/station/extract':
        if (!state.loggedIn) return res(401, { error: 'auth' })
        if (state.relay !== 'repaired') return res(409, { ok: false, error: 'relay_not_ready' })
        if (faultOn() && !state.extractor) return res(409, { ok: false, error: 'fault_active' })
        state.extractor = true
        return res(200, station({ already: false }))
      case 'POST /api/station/storage': {
        if (!state.loggedIn) return res(401, { error: 'auth' })
        state.storageBodies.push(body)
        const s = state.storage
        if (s === undefined) return res(404, { ok: false, error: 'not_found' })
        if (state.relay !== 'repaired') return res(409, { ok: false, error: 'relay_not_ready' })
        if (s.worksTier !== null) return res(200, station({ already: true }))
        const up = UP[s.tier + 1]
        if (!up) return res(409, { ok: false, error: 'storage_max' })
        if (state.metal < up[0]) return res(409, { ok: false, error: 'insufficient_funds' })
        state.metal -= up[0]
        s.worksTier = s.tier + 1
        s.worksLeft = up[1]
        return res(200, station({ already: false }))
      }
      case 'GET /api/event':
        return state.loggedIn ? res(200, { ok: true, event: eventView() }) : res(401, { error: 'auth' })
      case 'POST /api/event/calibrate': {
        if (!state.loggedIn) return res(401, { error: 'auth' })
        state.eventBodies.push(body)
        const v = body.value
        if (typeof v !== 'number' || !Number.isInteger(v) || v < 1 || v > 7) return res(422, { ok: false, error: 'invalid_value' })
        const e = state.event
        if (e === null) return res(409, { ok: false, error: 'no_event' })
        if (e.status !== 'open') return res(409, { ok: false, error: e.outcome === 'attempts' ? 'attempts_exhausted' : 'event_closed' })
        if (state.metal < 5) return res(409, { ok: false, error: 'insufficient_funds' })
        state.metal -= 5
        e.tries.push(v)
        const hint = hintOf(v, e.target)
        const closed = hint === 'ok' || e.tries.length >= 3
        if (closed) {
          e.status = hint === 'ok' ? 'succeeded' : 'failed'
          e.outcome = hint === 'ok' ? 'success' : 'attempts'
          if (hint === 'ok') {
            e.bonus = Math.max(0, Math.min(10, 200 - state.metal))
            state.metal += e.bonus
          }
          state.batteryPercent = hint === 'ok' ? 100 : 0
          notifyEnd(hint === 'ok', e.tries.length)
        }
        return res(200, { ok: true, calibration: { attempt: e.tries.length, hint, closed }, event: eventView(), station: station() })
      }
      case 'GET /api/report':
        if (!state.loggedIn) return res(401, { error: 'auth' })
        if (state.journalDown) return res(500, { ok: false, error: 'server_error' })
        return res(200, { ok: true, report: state.report, until: state.until })
      case 'POST /api/report/ack':
        if (!state.loggedIn) return res(401, { error: 'auth' })
        if (typeof body.until !== 'number' || body.until > state.until) return res(422, { ok: false, error: 'invalid_value' })
        state.acked.push(body.until)
        return res(200, { ok: true, acked: body.until })
      case 'GET /api/inbox':
        if (!state.loggedIn) return res(401, { error: 'auth' })
        if (state.journalDown) return res(500, { ok: false, error: 'server_error' })
        return res(200, inbox())
      case 'POST /api/inbox/read': {
        if (!state.loggedIn) return res(401, { error: 'auth' })
        state.readBodies.push(body)
        const ids = Array.isArray(body.ids) ? (body.ids as number[]) : null
        const upto = body.upto
        // Exactement une des deux formes ; la borne est un entier >= 1 (l'ancienne forme {all:true} n'existe plus)
        if ((ids === null) === (upto === undefined)) return res(422, { ok: false, error: 'invalid_value' })
        if (ids === null && (typeof upto !== 'number' || !Number.isInteger(upto) || upto < 1)) return res(422, { ok: false, error: 'invalid_value' })
        let marked = 0
        for (const n of state.notifications) {
          const hit = ids ? ids.includes(n.id) : n.id <= (upto as number) && (!state.mute || n.priority !== 'info')
          if (hit && !n.read) { n.read = true; marked++ }
        }
        return res(200, inbox({ marked }))
      }
      case 'POST /api/inbox/prefs':
        if (!state.loggedIn) return res(401, { error: 'auth' })
        if (typeof body.mute_info !== 'boolean') return res(422, { ok: false, error: 'invalid_value' })
        state.mute = body.mute_info
        return res(200, inbox())
      case 'GET /api/guild':
        if (!state.guild) break
        return state.loggedIn ? res(200, { ok: true, ...state.guild.view }) : res(401, { error: 'auth' })
      case 'POST /api/register':
        if (String(body.password).length < 12) return res(422, { ok: false, errors: { password: 'password_short' } })
        return res(200, { ok: true, message: 'registration_received' })
      case 'POST /api/verify-email':
        return body.token === state.verifyToken ? res(200, { ok: true }) : res(400, { ok: false, error: 'token_invalid' })
      case 'POST /api/resend-verification':
        return res(200, { ok: true, message: 'resend_requested' })
      case 'POST /api/reset':
        if (body.token !== state.verifyToken) return res(400, { ok: false, error: 'token_invalid' })
        if (String(body.password).length < 12) return res(422, { ok: false, errors: { password: 'password_short' } })
        return res(200, { ok: true })
      default:
        break
    }
    // 0.2-1 : guildes. Le corps reçu est noté ; la réponse est celle préparée par le test (state.guild.next[route]),
    // sinon la vue courante. La création débite le métal comme le serveur (coût lu dans la vue, jamais dans le corps).
    if (state.guild && state.loggedIn && path.startsWith('/api/guilds?') && method === 'GET') return res(200, { ok: true, ...state.guild.search })
    if (state.guild && state.loggedIn && method === 'POST' && path.startsWith('/api/guild/')) {
      state.guildBodies.push({ path, body })
      const next = state.guild.next[path]
      if (next) {
        delete state.guild.next[path]
        if (next.status !== 200) return res(next.status, { ok: false, ...next.body })
        state.guild.view = next.body
      }
      if (path === '/api/guild/donate' && !next) {
        // Comme le serveur : le plafond et le solde sont vérifiés ici, jamais crus du client
        const c = state.guild.view.citadel as Json
        const n = body.amount
        if (typeof n !== 'number' || !Number.isInteger(n) || n < 1 || typeof body.donation_id !== 'string') return res(422, { ok: false, error: 'invalid_value' })
        if (n > Number(c.can_give)) return res(409, { ok: false, error: 'donation_cap' })
        if (n > state.metal) return res(409, { ok: false, error: 'insufficient_funds' })
        state.metal -= n
        state.guild.view = { ...state.guild.view, citadel: { ...c, metal: Number(c.metal) + n, given_today: Number(c.given_today) + n, can_give: Number(c.can_give) - n } }
        return res(200, { ok: true, ...state.guild.view, station: station(), donation: { amount: n, replayed: false } })
      }
      if (path === '/api/guild/create') {
        const cost = Number((state.guild.view.settings as Json).create_cost)
        state.metal -= cost
        return res(200, { ok: true, ...state.guild.view, station: station() })
      }
      return res(200, { ok: true, ...state.guild.view })
    }
    return res(404, { error: 'Page introuvable' })
  }
  return { state, fetch: mockFetch as typeof fetch }
}
