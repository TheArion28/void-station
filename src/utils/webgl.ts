export function canUseWebGL(): boolean {
  if (new URLSearchParams(window.location.search).get('mode') === '2d') return false
  try {
    const canvas = document.createElement('canvas')
    return !!(canvas.getContext('webgl2') || canvas.getContext('webgl'))
  } catch {
    return false
  }
}