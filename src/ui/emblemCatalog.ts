import { t, tf, type StringId } from '../i18n/t'

/** 0.2-5 : catalogue des emblèmes, numéroté comme le serveur (GuildRules::EMBLEM_SYMBOLS, EMBLEM_COLORS). */
export const EMBLEM_SYMBOLS = 12
export const EMBLEM_COLORS = 8

export const COLOR_HEX: Record<number, string> = {
  1: '#f0a830', 2: '#3cc8e0', 3: '#3cc878', 4: '#e04858', 5: '#a070e8', 6: '#c8ccd4', 7: '#f0d040', 8: '#4888f0',
}

export const symbolName = (n: number): string => t(`emblem.symbol.${n}` as StringId)
export const colorName = (n: number): string => t(`emblem.color.${n}` as StringId)
export const emblemName = (symbol: number, color: number): string => tf('emblem.name', { s: symbolName(symbol), c: colorName(color) })

