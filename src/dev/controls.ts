// Réglages en direct (Leva) : uniquement en développement.
// En production, la CSP du jeu interdit les styles en ligne que Leva injecte : on n'importe donc pas Leva
// (le bloc ci-dessous est supprimé du build) et chaque réglage prend sa valeur par défaut.
import type { useControls as LevaUseControls } from 'leva'

type UseControls = typeof LevaUseControls

const defaults = ((_folder: string, schema: Record<string, { value: unknown }>) => {
  const out: Record<string, unknown> = {}
  for (const [key, def] of Object.entries(schema)) out[key] = def.value
  return out
}) as unknown as UseControls

export let useControls: UseControls = defaults

if (import.meta.env.DEV) {
  const leva = await import('leva')
  useControls = leva.useControls
}
