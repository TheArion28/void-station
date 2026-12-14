import { fr } from './fr'

export type StringId = keyof typeof fr

export const t = (id: StringId): string => fr[id]