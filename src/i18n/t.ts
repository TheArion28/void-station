import { fr } from './fr'
import { frGame } from './fr.game'

const all = { ...fr, ...frGame }

export type StringId = keyof typeof all

export const t = (id: StringId): string => all[id]

/** Texte à variables : tf('station.repair', { cost: 20 }) remplace {cost}. */
export const tf = (id: StringId, vars: Record<string, string | number>): string =>
  Object.entries(vars).reduce((s, [k, v]) => s.split(`{${k}}`).join(String(v)), all[id] as string)
