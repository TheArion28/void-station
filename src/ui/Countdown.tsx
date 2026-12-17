import { useEffect, useState } from 'react'

/** m:ss, ou h:mm:ss au-delà d'une heure (les pannes durent jusqu'à 3 h, les instabilités 24 h). */
function clock(total: number): string {
  const s = Math.max(0, Math.floor(total))
  const h = Math.floor(s / 3600)
  const m = Math.floor((s % 3600) / 60)
  const sec = String(s % 60).padStart(2, '0')
  return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${sec}` : `${m}:${sec}`
}

/** Compte à rebours local. Remonté à chaque nouvelle réponse du serveur (key), qui reste l'autorité. */
export default function Countdown({ seconds, onDone }: { seconds: number; onDone: () => void }) {
  const [elapsed, setElapsed] = useState(0)
  useEffect(() => {
    const id = window.setInterval(() => setElapsed((e) => e + 1), 1000)
    return () => window.clearInterval(id)
  }, [])
  useEffect(() => {
    // seconds > 0 : un décompte à zéro dès le départ ne doit jamais relancer une relecture en boucle
    if (seconds > 0 && elapsed === seconds) onDone()
  }, [elapsed, seconds, onDone])
  return <span role="timer">{clock(Math.max(0, seconds - elapsed))}</span>
}
