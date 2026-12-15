# Deploy (api-community)

**Um único workflow:** `.github/workflows/deploy.yml`

| Step | Job | Função |
|------|-----|--------|
| 1 | `configure` | Mapeia branch → path, domínio, auth, bootstrap |
| 2 | `deploy` | SSH + git/submodules/composer/migrations (usa outputs do step 1) |
| 3 | `tests` | PHPUnit após deploy |

## Triggers

- `push` em `dev` | `staging` | `master`
- `workflow_dispatch` com escolha do target

Para investigar falhas HTTP 500 em produção, execute manualmente `Deploy` com
target `master` e operação `inspect-prod-errors`. A operação é somente leitura,
consulta os últimos 1.000 registros de `var/log/prod.log` e mostra até 40 erros
sem imprimir o contexto completo da requisição; parâmetros OAuth são mascarados.
Ela não executa deploy, migrations ou PHPUnit.

## Config por ambiente (step 1)

| env | branch | remote path | messenger domain | auth | secrets |
|-----|--------|-------------|------------------|------|---------|
| dev | dev | `/var/www/api-community-dev` | d.controleonline.com | password | `DEV_HOST`, `DEV_USER`, `DEV_PASS` |
| staging | staging | `/var/www/api-community` | s.controleonline.com | SSH key + passphrase | `STAGING_HOST`, `STAGING_USER`, `STAGING_KEY`, `STAGING_PASS` |
| master | master | `~/sistemas/controleonline/api` | api.controleonline.com | key | `API_HOST`, `USER`, `CONTROLEONLINE`, `PORT` |

GitHub **Environments** usados: `dev`, `staging`, `production` (protection rules opcionais).

## Regras

1. Staging **não** usa secrets `DEV_*`.
2. Cada deploy sincroniza **só** `origin/<branch>` no parent e nos submodules.
3. **LaveGo** (whitelabel) fica fora deste fluxo: os deploys estão em `ControleOnline/lave-go-api` (app-community#1814).

## Secrets

Settings → Secrets and variables → Actions (repo ou org):

- Dev: `DEV_HOST`, `DEV_USER`, `DEV_PASS`
- Salto para produção: `PROD_PROXY_HOST`, `PROD_PROXY_USER`, `PROD_PROXY_KEY` (gateway SSH `ssh.controleonline.com`: único servidor de onde a produção aceita SSH)
- Hospedagem web de staging e dev (só FTP): `STAGING_FTP_HOST`, `STAGING_FTP_USER`, `STAGING_FTP_PASS` e `DEV_FTP_HOST`, `DEV_FTP_USER`, `DEV_FTP_PASS`. Depois do deploy no servidor de aplicação (que mantém cron e websocket), o job espelha por FTP só os arquivos alterados (`bin`, `config`, `migrations`, `src`, `templates`, `translations`, `vendor`, `public` → `public_html` e os arquivos da raiz) e renomeia `var/cache/prod` para `var/cache/prod.old-<sha>`; a próxima requisição recria o cache. Na hospedagem, agende uma vez por dia `bin/cleanup-stale-cache.sh` para apagar os caches renomeados. Sem esses secrets, o espelhamento é pulado.
- Staging: `STAGING_HOST`, `STAGING_USER`, `STAGING_KEY` (private key), `STAGING_PASS` (key passphrase)
- Production: `API_HOST`, `USER`, `CONTROLEONLINE`, `PORT`
