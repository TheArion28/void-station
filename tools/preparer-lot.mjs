// tools/preparer-lot.mjs : prépare l'envoi d'un lot vers les serveurs, depuis le poste de développement.
//
//   node tools/preparer-lot.mjs NOM          (ex. : node tools/preparer-lot.mjs 0.1b-8B)
//
// À lancer à la racine du dépôt, APRÈS `npm run build` et la copie de dist vers server\public si le front a changé.
// Fichiers retenus : tout ce qui, sous server/, diffère de la référence refs/deployed/prod (modifiés, ajoutés ou non suivis).
// Ordre d'installation sûr : migrations, droits, nouveaux fichiers (le modèle avant ses appelants), fichiers modifiés,
// fichiers du front, et server/public/index.html en tout dernier.
// Produit dans <Téléchargements>\void-lots : lot-NOM.tar (à envoyer en mode BINAIRE) et lot-NOM.sha256 (empreintes,
// lues par server/bin/deploy-lot.sh). Rien n'est envoyé ni modifié dans le dépôt.
import { execFileSync, spawnSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { existsSync, mkdirSync, readFileSync, statSync, writeFileSync } from 'node:fs'
import { homedir } from 'node:os'
import { join } from 'node:path'

const name = process.argv[2] ?? ''
const stop = (msg) => { console.log(`ARRET : ${msg}`); process.exit(1) }
if (!/^[A-Za-z0-9._-]{1,40}$/.test(name)) stop('usage : node tools/preparer-lot.mjs NOM (lettres, chiffres, . _ -)')
if (!existsSync('server') || !existsSync('.git')) stop('lancez le script à la racine du dépôt (C:\\Dev\\void-station)')

const git = (...args) => execFileSync('git', args, { encoding: 'utf8' }).split('\n').map((l) => l.trim()).filter(Boolean)
try { git('rev-parse', '--verify', 'refs/deployed/prod') } catch { stop('référence refs/deployed/prod absente (git update-ref refs/deployed/prod <commit déployé>)') }

const changed = git('diff', '--name-only', '--diff-filter=ACMR', 'refs/deployed/prod', '--', 'server')
const untracked = git('ls-files', '--others', '--exclude-standard', '--', 'server')
const deleted = git('diff', '--name-only', '--diff-filter=D', 'refs/deployed/prod', '--', 'server')
const known = new Set(git('ls-tree', '-r', '--name-only', 'refs/deployed/prod', '--', 'server'))
const files = [...new Set([...changed, ...untracked])].filter((f) => !/^server\/(config|storage)\//.test(f))
if (files.length === 0) stop('aucun fichier serveur ne diffère de refs/deployed/prod')

const rank = (f) => {
  if (f.startsWith('server/database/migrations/')) return 0
  if (f.startsWith('server/database/grants/')) return 1
  if (f === 'server/public/index.html' || f === 'server/public-hq/index.html') return 6
  if (f.startsWith('server/public/') || f.startsWith('server/public-hq/assets/')) return 5
  return known.has(f) ? 3 : 2
}
files.sort((a, b) => rank(a) - rank(b) || a.localeCompare(b))

const TEXT = /\.(php|sh|sql|mjs|js|ts|tsx|css|html|md|txt|json|svg)$/
const lines = []
for (const f of files) {
  if (/[^A-Za-z0-9._/-]/.test(f)) stop(`nom de fichier non pris en charge : ${f}`)
  const buf = readFileSync(f)
  if (TEXT.test(f) && buf.includes(13)) stop(`${f} a des fins de ligne CRLF (attendu LF, voir .gitattributes)`)
  if (statSync(f).size > 10 * 1024 * 1024) stop(`${f} dépasse 10 Mo`)
  lines.push(`${createHash('sha256').update(buf).digest('hex')}  ${f}`)
}

const out = join(homedir(), 'Downloads', 'void-lots')
mkdirSync(out, { recursive: true })
const list = join(out, `lot-${name}.txt`), sums = join(out, `lot-${name}.sha256`), tar = join(out, `lot-${name}.tar`)
writeFileSync(list, files.join('\n') + '\n')
writeFileSync(sums, lines.join('\n') + '\n')
const t = spawnSync('tar', ['-cf', tar, '-T', list], { encoding: 'utf8' })
if (t.status !== 0) stop(`tar a échoué : ${t.stderr || t.error}`)
const inTar = spawnSync('tar', ['-tf', tar], { encoding: 'utf8' }).stdout.split('\n').filter(Boolean).length
if (inTar !== files.length) stop(`l'archive contient ${inTar} fichier(s) au lieu de ${files.length}`)

console.log(`Lot ${name} : ${files.length} fichier(s) serveur, dans l'ordre d'installation :`)
for (const f of files) console.log(`  ${known.has(f) ? 'modifié ' : 'nouveau  '} ${f}`)
if (deleted.length > 0) {
  console.log('ATTENTION : fichiers supprimés depuis le dernier déploiement (non traités, à retirer à la main sur le serveur) :')
  for (const f of deleted) console.log(`  ${f}`)
}
console.log(`=== PRET : ${tar}`)
console.log(`           ${sums}`)
console.log(`Empreinte de l'archive : ${createHash('sha256').update(readFileSync(tar)).digest('hex').slice(0, 16)}`)
