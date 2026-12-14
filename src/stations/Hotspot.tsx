import { useMemo, useRef, useState } from 'react'
import { useFrame } from '@react-three/fiber'
import { Html, useCursor } from '@react-three/drei'
import type { Mesh } from 'three'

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
  size?: number
}

export default function Hotspot({ info, position, active, onSelect, size = 0.18 }: Props) {
  const [hovered, setHovered] = useState(false)
  const ref = useRef<Mesh>(null)
  const reduce = useMemo(() => window.matchMedia('(prefers-reduced-motion: reduce)').matches, [])
  useCursor(hovered)

  useFrame(({ clock }) => {
    if (!ref.current) return
    const s = reduce || active ? 1 : 1 + 0.25 * Math.sin(clock.elapsedTime * 3)
    ref.current.scale.setScalar(s)
  })

  return (
    <group position={position}>
      <mesh
        ref={ref}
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
        <sphereGeometry args={[size, 16, 16]} />
        <meshBasicMaterial color={active || hovered ? '#ffffff' : '#ffb347'} />
      </mesh>
      {active && (
        <Html position={[size + 0.15, size + 0.15, 0]} zIndexRange={[10, 0]}>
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