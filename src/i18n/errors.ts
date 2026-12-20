import type { StringId } from './t'

const MAP: Record<string, StringId> = {
  network: 'err.network',
  auth: 'err.auth',
  forbidden: 'err.forbidden',
  csrf_expired: 'err.csrf_expired',
  rate_limited: 'err.rate_limited',
  too_many_attempts: 'err.too_many_attempts',
  invalid_credentials: 'err.invalid_credentials',
  insufficient_funds: 'err.insufficient_funds',
  relay_not_ready: 'err.relay_not_ready',
  fault_active: 'err.fault_active',
  storage_max: 'err.storage_max',
  invalid_value: 'err.invalid_value',
  no_event: 'err.no_event',
  event_closed: 'err.event_closed',
  attempts_exhausted: 'err.attempts_exhausted',
  token_invalid: 'err.token_invalid',
  registration_closed: 'err.registration_closed',
  username_taken: 'err.username_taken',
  username_invalid: 'err.username_invalid',
  username_reserved: 'err.username_reserved',
  email_invalid: 'err.email_invalid',
  password_short: 'err.password_short',
  password_long: 'err.password_long',
  password_chars: 'err.password_chars',
  password_contains_identity: 'err.password_contains_identity',
  password_weak: 'err.password_weak',
  server_error: 'err.server_error',
}

/** Code d'erreur de l'API -> identifiant de chaîne. Un code inconnu donne un message générique. */
export function errorId(code: string): StringId {
  return MAP[code] ?? 'err.generic'
}
