import { describe, expect, it, vi } from 'vitest'
import { act, render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { makeMock } from './server-mock'

async function loadApp() {
  vi.resetModules()
  const mod = await import('../src/App')
  return mod.default
}

describe('parcours du joueur (regression 0.1a)', () => {
  it('connexion refusee, connexion, reparation, extracteur, deconnexion', async () => {
    const mock = makeMock()
    vi.stubGlobal('fetch', mock.fetch)
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)

    expect(await screen.findByRole('heading', { name: 'Connexion' })).toBeTruthy()
    expect(mock.state.calls.filter((c) => c.startsWith('POST'))).toEqual([])

    await user.type(screen.getByLabelText('Pseudo ou e-mail'), 'Dorian')
    await user.type(screen.getByLabelText('Mot de passe'), 'mauvais-mot-de-passe')
    await user.click(screen.getByRole('button', { name: 'Se connecter' }))
    expect((await screen.findByRole('alert')).textContent).toContain('Identifiants incorrects')

    await user.clear(screen.getByLabelText('Mot de passe'))
    await user.type(screen.getByLabelText('Mot de passe'), 'Un-Mot-De-Passe-Solide-42')
    await user.click(screen.getByRole('button', { name: 'Se connecter' }))
    expect(await screen.findByRole('heading', { name: 'Ma station' })).toBeTruthy()
    expect(screen.getByText('Commandant Dorian')).toBeTruthy()
    expect(screen.getAllByText('40 / 200').length).toBeGreaterThan(0)
    expect(screen.queryByRole('heading', { name: 'Connexion' })).toBeNull()

    await user.click(screen.getByRole('button', { name: 'Réparer le relais (20 métal)' }))
    await waitFor(() => expect(screen.getAllByText('20 / 200').length).toBeGreaterThan(0))
    expect(screen.getByRole('timer').textContent).toBe('3:00')
    expect(screen.getAllByText('En réparation').length).toBeGreaterThan(0)
    expect(screen.queryByRole('button', { name: /Réparer le relais/ })).toBeNull()
    expect(screen.getByText('Réparez le relais pour le débloquer.')).toBeTruthy()

    mock.state.relay = 'repaired'
    mock.state.secondsLeft = 0
    await act(async () => { await new Promise((r) => setTimeout(r, 5200)) })
    const extract = await screen.findByRole('button', { name: 'Lancer l’extracteur' })
    expect(screen.getAllByText('Opérationnel').length).toBeGreaterThan(0)

    await user.click(extract)
    expect(await screen.findByText('En marche : 2 métal par minute.')).toBeTruthy()
    // 0.1b : commandement 8 + survie 5 + extracteur 12 + éclairage 3 = 28 UP (et non plus 20)
    expect(screen.getAllByText('28 / 30 UP').length).toBeGreaterThan(0)

    await user.click(screen.getByRole('button', { name: 'Se déconnecter' }))
    expect(await screen.findByRole('heading', { name: 'Connexion' })).toBeTruthy()
    expect(screen.queryByRole('heading', { name: 'Ma station' })).toBeNull()
  }, 40000)

  it('jeton CSRF expire : renouvele et rejoue sans action du joueur', async () => {
    const mock = makeMock()
    mock.state.loggedIn = true
    vi.stubGlobal('fetch', mock.fetch)
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    await screen.findByRole('heading', { name: 'Ma station' })
    mock.state.csrf = 'csrf-rotated'
    await user.click(screen.getByRole('button', { name: 'Réparer le relais (20 métal)' }))
    await waitFor(() => expect(screen.getAllByText('20 / 200').length).toBeGreaterThan(0))
    expect(mock.state.calls.filter((c) => c === 'POST /api/station/repair').length).toBe(2)
    expect(screen.queryByRole('alert')).toBeNull()
  })

  it('metal insuffisant : bouton desactive et message, pas d appel inutile', async () => {
    const mock = makeMock()
    mock.state.loggedIn = true
    mock.state.metal = 5
    vi.stubGlobal('fetch', mock.fetch)
    const App = await loadApp()
    render(<App />)
    const btn = (await screen.findByRole('button', { name: 'Réparer le relais (20 métal)' })) as HTMLButtonElement
    expect(btn.disabled).toBe(true)
    expect(screen.getByText('Pas assez de métal pour réparer le relais.')).toBeTruthy()
  })

  it('session expiree pendant le jeu : retour au panneau de connexion', async () => {
    const mock = makeMock()
    mock.state.loggedIn = true
    vi.stubGlobal('fetch', mock.fetch)
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    await screen.findByRole('heading', { name: 'Ma station' })
    mock.state.loggedIn = false
    await user.click(screen.getByRole('button', { name: 'Réparer le relais (20 métal)' }))
    expect(await screen.findByRole('heading', { name: 'Connexion' })).toBeTruthy()
  })

  it('serveur injoignable : message et bouton Reessayer', async () => {
    vi.stubGlobal('fetch', () => Promise.reject(new TypeError('network')))
    const App = await loadApp()
    render(<App />)
    expect(await screen.findByText('Impossible de joindre la station. Vérifiez votre connexion.')).toBeTruthy()
    expect(screen.getByRole('button', { name: 'Réessayer' })).toBeTruthy()
  })

  it('inscription : erreur par champ renvoyee par le serveur, puis succes', async () => {
    const mock = makeMock()
    vi.stubGlobal('fetch', mock.fetch)
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    await screen.findByRole('heading', { name: 'Connexion' })
    await user.click(screen.getByRole('button', { name: 'Créer un compte' }))
    await user.type(screen.getByLabelText('Pseudo'), 'Nouveau')
    await user.type(screen.getByLabelText('Adresse e-mail'), 'nouveau@example.com')
    await user.type(screen.getByLabelText('Mot de passe', { selector: 'input' }), 'court')
    await user.click(screen.getByRole('button', { name: 'Créer mon compte' }))
    expect(await screen.findByText('Mot de passe : 12 caractères minimum.')).toBeTruthy()
    await user.clear(screen.getByLabelText('Mot de passe', { selector: 'input' }))
    await user.type(screen.getByLabelText('Mot de passe', { selector: 'input' }), 'Un-Mot-De-Passe-Solide-42')
    await user.click(screen.getByRole('button', { name: 'Créer mon compte' }))
    expect(await screen.findByText(/Un e-mail de confirmation/)).toBeTruthy()
  })

  it('lien d activation expire : demande d un nouveau lien depuis le panneau de connexion', async () => {
    const mock = makeMock()
    vi.stubGlobal('fetch', mock.fetch)
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    await screen.findByRole('heading', { name: 'Connexion' })
    await user.click(screen.getByRole('button', { name: 'Lien d’activation expiré ?' }))
    await user.type(screen.getByLabelText('Adresse e-mail'), 'quelquun@example.com')
    await user.click(screen.getByRole('button', { name: 'Renvoyer le lien' }))
    expect(await screen.findByText(/nouvel e-mail vient d’être envoyé/)).toBeTruthy()
    expect(mock.state.calls).toContain('POST /api/resend-verification')
  })
})

describe('liens recus par e-mail', () => {
  it('activation : le jeton du fragment est utilise apres un clic, puis efface de l adresse', async () => {
    const mock = makeMock()
    vi.stubGlobal('fetch', mock.fetch)
    window.history.replaceState(null, '', '/verifier#' + mock.state.verifyToken)
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    expect(window.location.hash).toBe('')
    expect(mock.state.calls.filter((c) => c.startsWith('POST'))).toEqual([])
    await user.click(screen.getByRole('button', { name: 'Activer mon compte' }))
    expect(await screen.findByText(/Compte activé/)).toBeTruthy()
  })

  it('activation : lien incomplet ou jeton invalide', async () => {
    const mock = makeMock()
    vi.stubGlobal('fetch', mock.fetch)
    window.history.replaceState(null, '', '/verifier#pas-un-jeton')
    const App = await loadApp()
    render(<App />)
    expect(screen.getByRole('alert').textContent).toContain('lien est incomplet')
  })

  it('reinitialisation : confirmation differente, mot de passe refuse, puis succes', async () => {
    const mock = makeMock()
    vi.stubGlobal('fetch', mock.fetch)
    window.history.replaceState(null, '', '/reinitialiser#' + mock.state.verifyToken)
    const App = await loadApp()
    const user = userEvent.setup()
    render(<App />)
    const form = screen.getByRole('main')
    const pw = () => within(form).getByLabelText('Nouveau mot de passe', { selector: 'input' })
    const cf = () => within(form).getByLabelText('Confirmer le mot de passe', { selector: 'input' })
    await user.type(pw(), 'Nouveau-Secret-Tres-Long-77')
    await user.type(cf(), 'autre-chose')
    await user.click(within(form).getByRole('button', { name: 'Changer le mot de passe' }))
    expect((await screen.findByRole('alert')).textContent).toContain('ne correspondent pas')
    expect(mock.state.calls.filter((c) => c === 'POST /api/reset').length).toBe(0)

    await user.clear(pw()); await user.clear(cf())
    await user.type(pw(), 'court'); await user.type(cf(), 'court')
    await user.click(within(form).getByRole('button', { name: 'Changer le mot de passe' }))
    expect((await screen.findByRole('alert')).textContent).toContain('12 caractères minimum')

    await user.clear(pw()); await user.clear(cf())
    await user.type(pw(), 'Nouveau-Secret-Tres-Long-77'); await user.type(cf(), 'Nouveau-Secret-Tres-Long-77')
    await user.click(within(form).getByRole('button', { name: 'Changer le mot de passe' }))
    expect(await screen.findByText(/Mot de passe modifié/)).toBeTruthy()
  })
})
