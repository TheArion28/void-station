import { useEffect, useState } from 'react'
import type { FormEvent } from 'react'
import { api } from '../api/client'
import { errorId } from '../i18n/errors'
import { t, type StringId } from '../i18n/t'
import Field from './Field'

type Kind = 'verify' | 'reset'

// Lu une seule fois au chargement : le jeton est dans le fragment (#), jamais envoyé au serveur ni écrit dans ses journaux
const TOKEN = (() => {
  const fragment = window.location.hash.replace(/^#/, '')
  return /^[a-f0-9]{64}$/.test(fragment) ? fragment : ''
})()

/** Pages ouvertes depuis les e-mails (/verifier et /reinitialiser). Le jeton n'est utilisé qu'après un clic. */
export default function TokenPage({ kind }: { kind: Kind }) {
  // Le jeton ne reste ni dans la barre d'adresse ni dans l'historique
  useEffect(() => {
    window.history.replaceState(null, '', window.location.pathname)
  }, [])
  const [password, setPassword] = useState('')
  const [confirm, setConfirm] = useState('')
  const [busy, setBusy] = useState(false)
  const [done, setDone] = useState(false)
  const [error, setError] = useState<StringId | null>(null)

  const title: StringId = kind === 'verify' ? 'token.verify.title' : 'token.reset.title'

  const submit = async (e: FormEvent<HTMLFormElement>) => {
    e.preventDefault()
    if (busy) return
    setError(null)
    if (kind === 'reset' && password !== confirm) {
      setError('token.mismatch')
      return
    }
    setBusy(true)
    const r = kind === 'verify' ? await api.verifyEmail(TOKEN) : await api.reset(TOKEN, password)
    if (r.ok) {
      setDone(true)
      setPassword('')
      setConfirm('')
    } else if (r.errors?.password) {
      setError(errorId(r.errors.password))
    } else {
      setError(errorId(r.error))
    }
    setBusy(false)
  }

  return (
    <main className="page-center">
      <section className="card page-card" aria-labelledby="token-title">
        <h1 id="token-title" className="card-title">{t(title)}</h1>

        {TOKEN === '' ? (
          <p className="card-error" role="alert">{t('token.missing')}</p>
        ) : done ? (
          <p className="card-ok" role="status">{t(kind === 'verify' ? 'token.verify.done' : 'token.reset.done')}</p>
        ) : (
          <form onSubmit={(e) => void submit(e)} noValidate>
            {kind === 'reset' && (
              <>
                <Field
                  label={t('auth.password.new')}
                  type="password"
                  value={password}
                  onChange={(e) => setPassword(e.target.value)}
                  autoComplete="new-password"
                  maxLength={128}
                  required
                  hint={t('auth.hint.password')}
                />
                <Field
                  label={t('auth.password.confirm')}
                  type="password"
                  value={confirm}
                  onChange={(e) => setConfirm(e.target.value)}
                  autoComplete="new-password"
                  maxLength={128}
                  required
                />
              </>
            )}
            {error && <p className="card-error" role="alert">{t(error)}</p>}
            {error && kind === 'verify' && <p className="card-note">{t('token.verify.expired')}</p>}
            <button type="submit" className="primary-btn" disabled={busy}>
              {busy ? t('auth.busy') : t(kind === 'verify' ? 'token.verify.button' : 'token.reset.button')}
            </button>
          </form>
        )}

        <a className="link-btn" href="/">{t('token.go')}</a>
      </section>
    </main>
  )
}
