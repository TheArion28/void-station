import { useState } from 'react'
import { Html, useCursor } from '@react-three/drei'

export type HotspotInfo = {
  id: string
  title: string
  status: string
  lines: string[]
}

type Props = {
  info: HotspotInfo
  position: [number, number, number]
  active: boolean
  onSelect: (id: string | null) => void
}

export default function Hotspot({ info, position, active, onSelect }: Props) {
  const [hovered, setHovered] = useState(false)
  useCursor(hovered)

  return (
    <group position={position}>
      <mesh
        onClick={(e) => {
          e.stopPropagation()
          onSelect(active ? null : info.id)
        }}
        onPointerOver={(e) => {
          e.stopPropagation()
          setHovered(true)
        }}
        onPointerOut={() => setHovered(false)}
      >
        <sphereGeometry args={[0.18, 16, 16]} />
        <meshBasicMaterial color={active || hovered ? '#ffffff' : '#ffb347'} />
      </mesh>
      {active && (
        <Html position={[0.3, 0.3, 0]} zIndexRange={[10, 0]}>
          <div className="holo-panel" role="dialog" aria-label={info.title}>
            <div className="holo-title">{info.title}</div>
            <div className="holo-status">{info.status}</div>
            <ul>
              {info.lines.map((line) => (
                <li key={line}>{line}</li>
              ))}
            </ul>
          </div>
        </Html>
      )}
    </group>
  )
}