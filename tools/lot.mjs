// tools/lot.mjs : prépare un lot sur le poste de développement, en une commande (Windows PowerShell 5.1 ou autre).
//
//   cd C:\Dev\void-station
//   node tools/lot.mjs NOM                    (ex. : node tools/lot.mjs 0.2-8)
//   node tools/lot.mjs NOM --deja-applique    (le lot est déjà dans le dépôt : on saute l'application du paquet)
//
// Étapes, chacune s'arrête net au premier échec (« === LOT ARRETE a l'etape N ») :
//   1. dépôt : lancé à la racine, aucun fichier modifié ou non suivi (sauf avec --deja-applique) ;
//   2. application du paquet, TOUT OU RIEN : <Téléchargements>\void-lots\lot-NOM\appliquer-NOM.mjs --verifier, puis sans option ;
//   3. front : tsc, eslint, vitest, build ;
//   4. copie du front compilé vers server\public (assets d'abord, index.html en dernier) ;
//   5. paquet du serveur : tools/preparer-lot.mjs NOM (archive et empreintes dans <Téléchargements>\void-lots).
// Fin : « === LOT PRET » avec ce qu'il reste à faire (envoi en mode BINAIRE, puis livrer.sh sur web-vm-01).
// Rien n'est commité ni poussé : la publication reste une étape à part, APRÈS la livraison verte.
import { spawnSync } from 'node:child_process'
import { copyFileSync, existsSync, mkdirSync, readdirSync, statSync } from 'node:fs'
import { homedir } from 'node:os'
import { join } from 'node:path'

const name = process.argv[2] ?? ''
const already = process.argv.includes('--deja-applique')
const stop = (msg) => { console.log(`ARRET : ${msg}`); process.exit(1) }
if (!/^[A-Za-z0-9._-]{1,40}$/.test(name)) stop('usage : node tools/lot.mjs NOM [--deja-applique]')
if (!existsSync('server') || !existsSync('.git') || !existsSync('package.json')) stop('lancez le script à la racine du dépôt (C:\\Dev\\void-station)')

let step = 0
const done = []
const title = (t) => { step += 1; console.log(`\n=== [${step}] ${t}`) }
const fail = (detail) => { console.log(`\n=== LOT ARRETE a l'etape ${step} : ${detail}`); process.exit(1) }
// Un interpréteur de commandes seulement pour npx et npm sous Windows (npx.cmd, npm.cmd), dont les arguments sont fixes.
// Jamais pour node : son chemin (« C:\Program Files\nodejs\node.exe ») serait coupé à l'espace (défaut vu au lot 0.2-7).
const sh = (cmd, args, label) => {
  const useShell = process.platform === 'win32' && (cmd === 'npx' || cmd === 'npm')
  const r = spawnSync(cmd, args, { stdio: 'inherit', shell: useShell })
  if (r.status !== 0) fail(`${label} (code ${r.status ?? r.error})`)
  done.push(label)
}
const out = (cmd, args) => spawnSync(cmd, args, { encoding: 'utf8' }).stdout ?? ''

title('dépôt')
const dirty = out('git', ['status', '--porcelain', '--untracked-files=all']).split('\n').filter(Boolean)
if (!already && dirty.length > 0) {
  console.log(dirty.slice(0, 10).join('\n'))
  fail(`${dirty.length} fichier(s) modifié(s) ou non suivi(s) : partez d'un dépôt propre (ou --deja-applique)`)
}
console.log(`OK     ${out('git', ['log', '-1', '--oneline']).trim()}`)
done.push('dépôt')

if (!already) {
  title('application du paquet (tout ou rien)')
  const dir = join(homedir(), 'Downloads', 'void-lots', `lot-${name}`)
  const script = join(dir, `appliquer-${name}.mjs`)
  if (!existsSync(script)) fail(`${script} introuvable : décompressez le zip du lot dans ${join(homedir(), 'Downloads', 'void-lots')}`)
  sh(process.execPath, [script, '--verifier'], 'contrôle du paquet')
  sh(process.execPath, [script], 'application du paquet')
}

title('front : tsc, eslint, vitest, build')
sh('npx', ['tsc', '-b'], 'tsc')
sh('npx', ['eslint', 'src', 'test'], 'eslint')
sh('npx', ['vitest', 'run'], 'vitest')
sh('npm', ['run', 'build'], 'build')

title('copie du front vers server/public')
if (!existsSync(join('dist', 'index.html')) || !existsSync(join('dist', 'assets'))) fail('dist/index.html ou dist/assets absent après le build')
mkdirSync(join('server', 'public', 'assets'), { recursive: true })
let n = 0
for (const f of readdirSync(join('dist', 'assets'))) {
  const src = join('dist', 'assets', f)
  if (!statSync(src).isFile()) continue
  copyFileSync(src, join('server', 'public', 'assets', f))
  n += 1
}
copyFileSync(join('dist', 'index.html'), join('server', 'public', 'index.html')) // en dernier : il référence les assets
console.log(`OK     ${n} fichier(s) d'assets, puis index.html`)
done.push('copie du front')

title('paquet du serveur')
sh(process.execPath, [join('tools', 'preparer-lot.mjs'), name], 'preparer-lot')

console.log(`\n=== LOT PRET : ${name} (${done.join(', ')})`)
console.log(`Suite : envoyez lot-${name}.tar et lot-${name}.sha256 en mode BINAIRE vers /home/admddurand/lot/ (web-vm-01),`)
console.log(`        puis, en root (su -) : bash /var/www/voidstation.shendow.fr/bin/livrer.sh ${name}`)
