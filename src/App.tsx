import { Suspense, lazy, useEffect, useMemo, useState } from 'react'
import { STATION_HOTSPOTS, type StationId } from './stations/types'
import { buildCitadelInfos, buildInfos } from './stations/infos'
import Hud from './ui/Hud'
import Nova from './ui/Nova'
import StationSwitcher from './ui/StationSwitcher'
import ModuleList from './ui/ModuleList'
import Fallback2D from './ui/Fallback2D'
import AudioToggle from './ui/AudioToggle'
import AuthPanel from './ui/AuthPanel'
import StationPanel from './ui/StationPanel'
import TokenPage from './ui/TokenPage'
import ReturnReport from './ui/ReturnReport'
import Inbox from './ui/Inbox'
import Calibration from './ui/Calibration'
import GuildPanel from './ui/GuildPanel'
import CitadelPanel from './ui/CitadelPanel'
import { canUseWebGL } from './utils/webgl'
import { t } from './i18n/t'
import { blip, setAmbienceStation } from './audio/ambience'
import { useGame } from './state/useGame'
import { useFaultSignal } from './state/useFaultSignal'
import { useJournal } from './state/useJournal'
import { useEvent } from './state/useEvent'
import { useGuild } from './state/useGuild'
import './ui/game.css'
import './ui/layout.css'

// Chargement différé : three.js n'est téléchargé que si WebGL est disponible
const Scene3D = lazy(() => import('./scene/Scene3D'))

const FADE_MS = 350

function Game() {
  const [webgl] = useState(canUseWebGL)
  const [station, setStation] = useState<StationId>('outpost')
  const [selected, setSelected] = useState<string | null>(null)
  const [fading, setFading] = useState(false)
  const game = useGame()
  // L'ouverture ou la fermeture d'un événement crée une notification : la boîte est relue à ce moment-là (useJournal)
  const journal = useJournal(game.phase === 'ready', game.state?.event?.open)
  const event = useEvent(game.phase === 'ready', game.state?.event, game.applyState, () => void game.refresh())
  // Guilde (0.2-1) : relue quand le nombre de notifications non lues change (une invitation, une exclusion…)
  const guild = useGuild(game.phase === 'ready', journal.inbox?.unread, game.applyState, () => void game.refresh())
  // DEC-085 : son et titre de l'onglet suivent la station du joueur, même pendant l'aperçu de la station de guilde
  useFaultSignal(game.phase === 'ready' ? game.state : null)

  // Station du joueur (OUTPOST) : valeurs réelles. Station de guilde (0.2-2) : valeurs de la guilde pour un membre, sinon aperçu.
  const real = station === 'outpost' ? game.state : null
  const gview = game.phase === 'ready' ? guild.view : null
  const infos = useMemo(() => (station === 'outpost' ? buildInfos(real) : buildCitadelInfos(gview)), [station, real, gview])
  const citadelHud = gview?.guild && gview.citadel
    ? { name: gview.guild.name, metal: gview.citadel.metal, capacity: gview.citadel.capacity, members: gview.guild.members.length, max: gview.guild.max_members }
    : null
  const onCitadel = station === 'citadel'

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') setSelected(null)
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [])

  useEffect(() => {
    setAmbienceStation(station)
  }, [station])

  const select = (id: string | null) => {
    if (id) blip()
    setSelected(id)
  }

  const switchTo = (next: StationId) => {
    if (next === station || fading) return
    setSelected(null)
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches
    if (reduce || !webgl) {
      setStation(next)
      return
    }
    setFading(true)
    window.setTimeout(() => {
      setStation(next)
      window.setTimeout(() => setFading(false), 50)
    }, FADE_MS)
  }

  const current = selected && STATION_HOTSPOTS[station].includes(selected) ? selected : null

  return (
    <div className="viewport">
      {webgl ? (
        <Suspense fallback={<div className="loading" role="status">{t('loading.station')}</div>}>
          <Scene3D station={station} selected={current} onSelect={select} infos={infos} />
        </Suspense>
      ) : (
        <Fallback2D selected={current} infos={infos} />
      )}
      <div className={fading ? 'fade on' : 'fade'} aria-hidden="true" />
      {/* Calque d'interface : positions absolues sur grand écran, grille sans chevauchement sur petit écran (ui/layout.css) */}
      <div className="ui">
        <StationSwitcher station={station} disabled={fading} onChange={switchTo} />
        <ModuleList station={station} selected={current} onSelect={select} />
        <AudioToggle />
        <Hud station={station} game={real} citadel={citadelHud} />
        <Nova station={station} selected={current} game={real} />

        {game.phase === 'loading' && <div className="side card" role="status">{t('game.loading')}</div>}
        {game.phase === 'anonymous' && <AuthPanel onLoggedIn={() => void game.loggedIn()} />}
        {game.phase === 'error' && (
          <div className="side card" role="alert">
            <p className="card-error">{t('game.error')}</p>
            <button type="button" className="primary-btn" onClick={game.reload}>{t('game.retry')}</button>
          </div>
        )}
        {game.phase === 'ready' && game.state && onCitadel && (
          <CitadelPanel view={guild.view} station={game.state} busy={guild.busy} notice={guild.notice} act={guild.act} onBack={() => switchTo('outpost')} />
        )}
        {game.phase === 'ready' && game.state && !onCitadel && (
          <StationPanel
            username={game.username}
            state={game.state}
            revision={game.revision}
            busy={game.busy}
            notice={game.notice}
            onRepair={() => void game.act('repair')}
            onExtract={() => void game.act('extract')}
            onStorage={() => void game.act('storage')}
            onRefresh={() => void game.refresh()}
            onLogout={() => void game.logout()}
            report={journal.report && <ReturnReport report={journal.report} onAck={() => void journal.ackReport()} />}
            event={
              event.view && (
                <Calibration
                  event={event.view}
                  metal={game.state.metal}
                  revision={game.revision}
                  busy={event.busy}
                  notice={event.notice}
                  onTry={(v) => void event.calibrate(v)}
                  onRefresh={() => void game.refresh()}
                />
              )
            }
          >
            {guild.view && (
              <GuildPanel
                view={guild.view}
                station={game.state}
                search={guild.search}
                busy={guild.busy}
                notice={guild.notice}
                dissolution={guild.dissolution}
                act={guild.act}
                onSearch={(q) => void guild.find(q)}
                username={game.username}
              />
            )}
            {journal.inbox && (
              <Inbox
                data={journal.inbox}
                onRead={(ids) => void journal.markRead(ids)}
                onReadAll={() => void journal.markAllRead()}
                onMute={(mute) => void journal.setMute(mute)}
              />
            )}
          </StationPanel>
        )}
      </div>
    </div>
  )
}

export default function App() {
  const path = window.location.pathname
  if (path === '/verifier') return <TokenPage kind="verify" />
  if (path === '/reinitialiser') return <TokenPage kind="reset" />
  return <Game />
}
