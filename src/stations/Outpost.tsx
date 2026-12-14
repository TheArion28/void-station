import { useRef } from 'react'
import { useFrame } from '@react-three/fiber'
import { useControls } from 'leva'
import type { Group } from 'three'
import Hotspot, { type HotspotInfo } from './Hotspot'
import type { StationProps } from './types'
import { t } from '../i18n/t'

const HULL = '#a3adbf'
const DARK = '#5a6275'
const ACCENT = '#4fd1c5'

const INFOS: Record<'reactor' | 'extractor' | 'command', HotspotInfo> = {
  reactor: { id: 'reactor', title: t('panel.reactor.title'), status: t('state.nominal'), lines: [t('panel.reactor.l1'), t('panel.reactor.l2')] },
  extractor: { id: 'extractor', title: t('panel.extractor.title'), status: t('state.active'), lines: [t('panel.extractor.l1'), t('panel.extractor.l2')] },
  command: { id: 'command', title: t('panel.command.title'), status: t('state.online'), lines: [t('panel.command.l1'), t('panel.command.l2')] },
}

export default function Outpost({ selected, onSelect }: StationProps) {
  const { coreRadius, coreHeight, armCount, armLength, ringSpeed } = useControls('OUTPOST', {
    coreRadius: { value: 1.2, min: 0.6, max: 2.5, step: 0.1 },
    coreHeight: { value: 3, min: 1.5, max: 6, step: 0.1 },
    armCount: { value: 3, min: 2, max: 6, step: 1 },
    armLength: { value: 1.6, min: 0.8, max: 3, step: 0.1 },
    ringSpeed: { value: 0.1, min: 0, max: 0.5, step: 0.01 },
  })

  const rotor = useRef<Group>(null)
  useFrame((_, delta) => {
    if (rotor.current) rotor.current.rotation.y += delta * ringSpeed
  })

  const ringRadius = coreRadius + armLength + 0.4
  const angles = Array.from({ length: armCount }, (_, i) => (i / armCount) * Math.PI * 2)
  const bottom = -coreHeight / 2
  const drillX = -(coreRadius + 1)

  return (
    <group>
      <mesh>
        <cylinderGeometry args={[coreRadius, coreRadius, coreHeight, 32]} />
        <meshStandardMaterial color={HULL} metalness={0.3} roughness={0.5} />
      </mesh>
      <mesh position={[0, coreHeight / 2, 0]}>
        <sphereGeometry args={[coreRadius, 32, 16, 0, Math.PI * 2, 0, Math.PI / 2]} />
        <meshStandardMaterial color={DARK} metalness={0.4} roughness={0.3} />
      </mesh>
      <mesh position={[0, bottom - 0.3, 0]}>
        <sphereGeometry args={[coreRadius * 0.6, 32, 16]} />
        <meshStandardMaterial color={ACCENT} emissive={ACCENT} emissiveIntensity={1.5} />
      </mesh>
      <mesh position={[0, coreHeight / 2 + coreRadius + 0.8, 0]}>
        <cylinderGeometry args={[0.04, 0.04, 1.6, 8]} />
        <meshStandardMaterial color={HULL} />
      </mesh>
      <mesh position={[-(coreRadius + 0.5), bottom + 0.2, 0]}>
        <boxGeometry args={[1, 0.25, 0.25]} />
        <meshStandardMaterial color={DARK} metalness={0.3} roughness={0.6} />
      </mesh>
      <mesh position={[drillX, bottom - 0.3, 0]} rotation={[Math.PI, 0, 0]}>
        <coneGeometry args={[0.35, 1, 16]} />
        <meshStandardMaterial color="#c9a227" metalness={0.3} roughness={0.5} />
      </mesh>
      <group ref={rotor}>
        {angles.map((angle) => (
          <group key={angle} rotation={[0, angle, 0]}>
            <mesh position={[coreRadius + armLength / 2, 0, 0]}>
              <boxGeometry args={[armLength, 0.3, 0.3]} />
              <meshStandardMaterial color={DARK} metalness={0.3} roughness={0.6} />
            </mesh>
            <mesh position={[ringRadius, 0, 0]}>
              <boxGeometry args={[0.8, 0.6, 0.8]} />
              <meshStandardMaterial color={HULL} metalness={0.3} roughness={0.5} />
            </mesh>
          </group>
        ))}
        <mesh rotation={[Math.PI / 2, 0, 0]}>
          <torusGeometry args={[ringRadius, 0.15, 16, 96]} />
          <meshStandardMaterial color={HULL} metalness={0.3} roughness={0.5} />
        </mesh>
      </group>
      <Hotspot info={INFOS.reactor} position={[coreRadius * 0.8, bottom - 0.3, 0]} active={selected === 'reactor'} onSelect={onSelect} />
      <Hotspot info={INFOS.extractor} position={[drillX, bottom - 1, 0]} active={selected === 'extractor'} onSelect={onSelect} />
      <Hotspot info={INFOS.command} position={[coreRadius * 0.75, coreHeight / 2 + coreRadius * 0.6, 0]} active={selected === 'command'} onSelect={onSelect} />
    </group>
  )
}