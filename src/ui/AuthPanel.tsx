import { useEffect, useState } from 'react'
import type { FormEvent } from 'react'
import { api } from '../api/client'
import { errorId } from '../i18n/errors'
import { t, type StringId } from '../i18n/t'
import Field from './Field'

type Mode = 'login' | 'register' | 'forgot' | 'resend'

type Props = { onLoggedIn: () => void }

const TITLE: Record<Mode, StringId> = {
  login: 'auth.title.login',
  register: 'auth.title.register',
  forgot: 'auth.title.forgot',
  resend: 'auth.title.resend',
}

const SUBMIT: Record<Mode, StringId> = {
  login: 'auth.submit.login',
  register: 'auth.submit.register',
  forgot: 'auth.submit.forgot',
  resend: 'auth.submit.resend',
}

/** Connexion, inscription, mot de passe oublié, renvoi du lien d'activation. Aucune règle de mot de passe n'est décidée ici : le serveur tranche. */
export default function AuthPanel({ onLoggedIn }: Props) {
  const [mode, setMode] = useState<Mode>('login')
  const [registrationOpen, setRegistrationOpen] = useState<boolean | null>(null)
  const [busy, setBusy] = useState(false)
  const [done, setDone] = useState<StringId | null>(null)
  const [error, setError] = useState<StringId | null>(null)
  const [fieldErrors, setFieldErrors] = useState<Record<string, StringId>>({})
  const [identifier, setIdentifier] = useState('')
  const [username, setUsername] = useState('')
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')

  // Ouvre une session uniquement quand le visiteur ouvre ce panneau (jeton CSRF)
  useEffect(() => {
    let alive = true
    void api.session().then((r) => {
      if (alive && r.ok) setRegistrationOpen(r.data.registration_open)
    })
    return () => {
      alive = false
    }
  }, [])

  const go = (next: Mode) => {
    setMode(next)
    setError(null)
    setDone(null)
    setFieldErrors({})
  }

  const submit = async (e: FormEvent<HTMLFormElement>) => {
    e.preventDefault()
    if (busy) return
    setBusy(true)
    setError(null)
    setFieldErrors({})

    if (mode === 'login') {
      const r = await api.login(identifier.trim(), password)
      if (r.ok) {
        setPassword('')
        onLoggedIn()
      } else {
        setError(errorId(r.error))
      }
    } else if (mode === 'register') {
      const r = await api.register(username.trim(), email.trim(), password)
      if (r.ok) {
        setPassword('')
        setDone('auth.registered')
      } else if (r.errors) {
        const next: Record<string, StringId> = {}
        for (const [field, code] of Object.entries(r.errors)) next[field] = errorId(code)
        setFieldErrors(next)
      } else {
        setError(errorId(r.error))
      }
    } else {
      const r = mode === 'forgot' ? await api.forgot(email.trim()) : await api.resendVerification(email.trim())
      if (r.ok) setDone(mode === 'forgot' ? 'auth.forgot.done' : 'auth.resend.done')
      else setError(errorId(r.error))
    }
    setBusy(false)
  }

  const closed = registrationOpen === false
  const withPassword = mode === 'login' || mode === 'register'

  return (
    <section className="side card" aria-labelledby="auth-title">
      <h2 id="auth-title" className="card-title">{t(TITLE[mode])}</h2>
      <p className="card-note">{t('auth.demo')}</p>

      {done ? (
        <>
          <p className="card-ok" role="status">{t(done)}</p>
          <button type="button" className="link-btn" onClick={() => go('login')}>{t('auth.link.back')}</button>
        </>
      ) : mode === 'register' && closed ? (
        <>
          <p className="card-error" role="status">{t('auth.registration.closed')}</p>
          <button type="button" className="link-btn" onClick={() => go('login')}>{t('auth.link.back')}</button>
        </>
      ) : (
        <form onSubmit={(e) => void submit(e)} noValidate>
          {mode === 'login' && (
            <Field label={t('auth.identifier')} value={identifier} onChange={(e) => setIdentifier(e.target.value)} autoComplete="username" maxLength={190} required />
          )}
          {mode === 'register' && (
            <Field
              label={t('auth.username')}
              value={username}
              onChange={(e) => setUsername(e.target.value)}
              autoComplete="username"
              maxLength={24}
              required
              error={fieldErrors.username ? t(fieldErrors.username) : undefined}
            />
          )}
          {mode !== 'login' && (
            <Field
              label={t('auth.email')}
              type="email"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              autoComplete="email"
              maxLength={190}
              required
              error={fieldErrors.email ? t(fieldErrors.email) : undefined}
            />
          )}
          {withPassword && (
            <Field
              label={t('auth.password')}
              type="password"
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              autoComplete={mode === 'login' ? 'current-password' : 'new-password'}
              maxLength={128}
              required
              hint={mode === 'register' ? t('auth.hint.password') : undefined}
              error={fieldErrors.password ? t(fieldErrors.password) : undefined}
            />
          )}

          {error && <p className="card-error" role="alert">{t(error)}</p>}

          <button type="submit" className="primary-btn" disabled={busy}>
            {busy ? t('auth.busy') : t(SUBMIT[mode])}
          </button>

          <div className="links">
            {mode === 'login' && (
              <>
                {!closed && <button type="button" className="link-btn" onClick={() => go('register')}>{t('auth.link.register')}</button>}
                <button type="button" className="link-btn" onClick={() => go('forgot')}>{t('auth.link.forgot')}</button>
                <button type="button" className="link-btn" onClick={() => go('resend')}>{t('auth.link.resend')}</button>
              </>
            )}
            {mode !== 'login' && (
              <button type="button" className="link-btn" onClick={() => go('login')}>{mode === 'register' ? t('auth.link.login') : t('auth.link.back')}</button>
            )}
          </div>
        </form>
      )}
    </section>
  )
}
