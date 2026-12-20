import { tf } from '../i18n/t'
import { COLOR_HEX, emblemName } from './emblemCatalog'

/**
 * Emblème collectif d'une guilde (0.2-5) : catalogue FIXE, numéroté comme le serveur (GuildRules::EMBLEM_SYMBOLS = 12,
 * EMBLEM_COLORS = 8). Aucun texte ni image venant des joueurs : le serveur ne garde que deux entiers.
 * Dessin vectoriel simple (attributs SVG, aucun style en ligne) ; la direction artistique viendra plus tard.
 */
/** Tracés sur une grille de 0 à 24. */
const SHAPES: Record<number, string> = {
  1: 'M12 2l2.9 6.6 7.1.6-5.4 4.7 1.6 7L12 17.3 5.8 21l1.6-7L2 9.2l7.1-.6z',
  2: 'M12 3a9 9 0 1 0 0 18 9 9 0 1 0 0-18zm0 4a5 5 0 1 1 0 10 5 5 0 1 1 0-10z',
  3: 'M17 4a5 5 0 1 1 0 10 5 5 0 1 1 0-10zM13 12L3 21l2-6-3-1 8-5z',
  4: 'M10 2h4l.6 3 2.4 1 2.6-1.7 2.8 2.8L20.700 9.700 21.700 12l-1 2.3 1.7 2.6-2.8 2.8-2.6-1.7-2.4 1-.6 3h-4l-.6-3-2.4-1-2.6 1.7-2.8-2.8L4.300 14.300 3.300 12l1-2.300-1.700-2.600 2.800-2.800L8 6l1.400-1zM12 9a3 3 0 1 0 0 6 3 3 0 1 0 0-6z',
  5: 'M12 2l8 3v6c0 5-3.500 9-8 11-4.500-2-8-6-8-11V5z',
  6: 'M12 2c1 4 6 6 6 12a6 6 0 0 1-12 0c0-3 2-5 3-7 0 2 1 3 2 3 0-3-1-5 1-8z',
  7: 'M12 2l7 7-7 13L5 9zM8 9h8l-4 9z',
  8: 'M15 3a9 9 0 1 0 6 15A7 7 0 1 1 15 3z',
  9: 'M13 2L4 14h6l-2 8 10-13h-6z',
  10: 'M2 12c3-5 7-7 10-7s7 2 10 7c-3 5-7 7-10 7s-7-2-10-7zm10-3a3 3 0 1 0 0 6 3 3 0 1 0 0-6z',
  11: 'M11 2h2v3h3v2h-3v11c2-.3 4-2 5-4h2c-1 4-4 7-8 7s-7-3-8-7h2c1 2 3 3.700 5 4V7H8V5h3z',
  12: 'M12 10a2 2 0 1 0 0 4 2 2 0 1 0 0-4zM12 3c-2 0-3 4-3 9s1 9 3 9 3-4 3-9-1-9-3-9zm0 2c.700 1 1 4 1 7s-.300 6-1 7c-.700-1-1-4-1-7s.300-6 1-7z',
}

type Props = { symbol: number; color: number; size?: number; decorative?: boolean }

export default function Emblem({ symbol, color, size = 28, decorative = false }: Props) {
  const d = SHAPES[symbol]
  const fill = COLOR_HEX[color]
  if (!d || !fill) return null
  return (
    <svg
      className="emblem"
      width={size}
      height={size}
      viewBox="0 0 24 24"
      role={decorative ? undefined : 'img'}
      aria-hidden={decorative ? true : undefined}
      aria-label={decorative ? undefined : tf('emblem.label', { name: emblemName(symbol, color) })}
    >
      <path d={d} fill={fill} fillRule="evenodd" />
    </svg>
  )
}
