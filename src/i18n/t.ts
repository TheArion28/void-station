import { fr } from './fr'
import { frGame } from './fr.game'
import { frAccount } from './fr.account'
import { frGuild } from './fr.guild'

const all = { ...fr, ...frGame, ...frAccount, ...frGuild }

export type StringId = keyof typeof all

export const t = (id: StringId): string => all[id]

/** Texte à variables : tf('station.repair', { cost: 20 }) remplace {cost}. */
export const tf = (id: StringId, vars: Record<string, string | number>): string =>
  Object.entries(vars).reduce((s, [k, v]) => s.split(`{${k}}`).join(String(v)), all[id] as string)
