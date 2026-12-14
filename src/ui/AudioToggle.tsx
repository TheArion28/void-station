import { useState } from 'react'
import { t } from '../i18n/t'
import { startAmbience, stopAmbience } from '../audio/ambience'

export default function AudioToggle() {
  const [on, setOn] = useState(false)

  const toggle = () => {
    if (on) stopAmbience()
    else startAmbience()
    setOn(!on)
  }

  return (
    <button type="button" className={on ? 'audio-btn active' : 'audio-btn'} aria-pressed={on} onClick={toggle}>
      {t(on ? 'audio.on' : 'audio.off')}
    </button>
  )
}