# GT-FRAMEWORK-004-REAUDIT-002: validação final de B1 e B2

## Decisão final

**APROVADO PARA RELEASE v0.1.0**

"gouveatech/persistence aprovado para release estável v0.1.0."

Os dois bloqueadores estão corrigidos e nenhuma regressão foi reproduzida.

## SHAs examinados

| Item | SHA |
|---|---|
| Candidato corrigido | `0b3543a1f84d1192ef3f3a5f8c86427e98ed669b` |
| Commit do relatório da correção | `a38175301d63b532407d973ad7937bdabfe40192` |
| Auditoria anterior | `433e231524b0050c4ee7e8010f23439e470dc0ad` |

`git diff 0b3543a a381753 --name-only` lista só `docs/mission/GT-FRAMEWORK-004-FIX.md`. Frente a `433e231`, o código mudou em dois arquivos de `src/`: `Migration/MigrationDiscoverer.php` e `Migration/MigrationRunner.php`. `composer.json`, `composer.lock`, exemplos e workflow não mudaram. Autor e committer são `Angelo Gouvea` (noreply) em todos os commits e não há menção a coautoria de IA.

## B1: resolvido

`discover()` agora usa `FilesystemIterator` com `SKIP_DOTS`, filtra por extensão `.php` e arquivo (ou link), trata falha de leitura como `MigrationDiscoveryException` e ordena com `sort(..., SORT_STRING)`. Validação de nome, data, link simbólico e prefixo de `realpath` não foram alteradas.

Reprodução independente do cenário original (`releases[1]/migrations`): antes, 0 migrações; agora, **1 migração**, em PHP 8.1.25 e 8.5.5.

Outros nomes de diretório, todos com 1 migração descoberta: `a{b,c}`, `x[!a]y`, `sp ace`, `dollar$x`, `q'uote`, `%25`. Diretório vazio devolve 0, sem erro. `*` e `?` não podem ser criados em Windows; esses casos ficam com o teste do candidato, que roda em Linux na CI.

Comportamento preservado, verificado por sonda:
- Ordem determinística: `…01_a`, `…01_a1`, `…01_a_`, `…02_b`.
- `.txt`, diretório `sub.php` e arquivo em subdiretório são ignorados e nada é executado fora da raiz.
- Rejeitados com `MigrationDiscoveryException`: `Bad.php`, timestamp curto, descrição com maiúscula, data inválida (`20261318…`), retorno que não é `MigrationInterface`, diretório inexistente e arquivo no lugar de diretório.

Uma mudança de comportamento, sem consequência de segurança: um arquivo oculto `.hidden.php` era ignorado pelo `glob()` e agora é rejeitado com erro explícito. Falha de forma ruidosa, não silenciosa; não bloqueia.

## B2: resolvido

`appliedMigrations()` agora aplica `ksort($applied, SORT_STRING)` depois de ler as linhas, e `rollbackLast()` usa a última chave dessa ordem. O resultado não depende mais da collation.

Reprodução original em banco `utf8mb4_unicode_ci` (MariaDB 10.4.32 isolado), IDs `_a1` e `_a_`:

| | Antes (`433e231`) | Agora (`0b3543a`) |
|---|---|---|
| `ORDER BY` do banco | `a_`, `a1` (diferente do PHP) | `a_`, `a1` (a collation continua diferente, como exigido) |
| `rollbackLast()` desfez | `…_a1` (errada) | `…_a_` (correta) |

Cadeia completa com três migrações (`a1`, `a_`, `zz`) na mesma collation:

- `migrate()` aplicou `a1`, `a_`, `zz`.
- 1º rollback desfez `zz`; tabelas e histórico de `a1` e `a_` ficaram.
- 2º rollback desfez `a_`; o histórico de `a1` ficou.
- 3º rollback desfez `a1`; o 4º devolveu `null`.
- Novo `migrate()` reaplicou as três na ordem original.

Aplicação e rollback seguem a mesma ordem de versões, `down()` roda para a migração certa e o histórico das não desfeitas é preservado.

## Regressões diretas

Sondas da auditoria anterior reexecutadas sobre o candidato corrigido:
- Concorrência SQLite com 3 processos: um aplicou, outro esperou e viu aplicado, o de timeout 0 recebeu `MigrationLockException`; 150 mil linhas inseridas uma vez.
- Checksum malformado e linha órfã de histórico continuam recusados; `DataLayer::transaction()` dentro de `up()` continua falhando de forma segura em SQLite.
- Ordem fora de sequência: `rollbackLast()` devolve a maior versão aplicada (`…03`), como o README agora declara.
- Execução prévia de arquivo válido antes de nome inválido e redeclaração de classe nomeada continuam existindo, agora documentadas como N3 e N2 e aceitas pela missão.

## Documentação N1 a N10

`README.md` (seção "Known migration limitations and deferred improvements"), `SECURITY.md` e `CHANGELOG.md` cobrem todos os itens. Conferi o que a missão pediu em particular:

- Falha parcial em MySQL exige reconciliação antes de nova tentativa, sem recuperação automática (N1).
- Migração deve retornar instância anônima; classe nomeada pode causar redeclaração fatal (N2).
- `rollbackLast()` desfaz a maior versão aplicada em ordem de string do PHP, não a mais recente no tempo (N4).
- Objetos com credenciais (`ConnectionConfig`, `ConnectionFactory`, `PersistenceServiceProvider`) não devem ser serializados nem passar por `var_export` (N6, `SECURITY.md`).
- Exceções encadeadas e rastreamentos não devem ser expostos (N7, N8, `SECURITY.md`).
- N3, N5, N9 e N10 também estão descritos. Nenhuma melhoria adiada foi exigida.

## Qualidade

| Verificação | Resultado |
|---|---|
| PHPUnit contra MariaDB isolado, PHP 8.1, 8.2, 8.3, 8.4, 8.5 | 27 testes, 66 asserções, 3 ignorados em cada versão |
| Ignorados | `*`/`?` em diretório (impossível em Windows), diretório ilegível e symlink real (sem privilégio); a CI roda em Linux |
| `composer validate --strict`, `composer audit --locked` | válido, sem avisos |
| Lint | 31 arquivos |
| PHPStan | sem erros |
| Quick Start (8.1) e demo MVC (8.5) | corretos |
| Code Audit `scan` | 44 arquivos, 0 achados |
| Autoria Git | 0 menções de IA, identidade correta |
| CI `50300688290` (head `0b3543a`) | 15/15 jobs |
| CI `50301500092` (head `a381753`) | 15/15 jobs |
| Tags, GitHub Releases, Packagist | nenhum; Packagist responde 404 |

## Limitações

O MySQL real foi MariaDB 10.4.32 em instância isolada (porta 33907, bancos `*_test`), encerrada ao fim; o banco de desenvolvimento da 3306 não foi tocado. A CI cobre MySQL 8.4. Symlink real e `*`/`?` em nomes de diretório dependem da CI em Linux. Conexões, multitenancy e arquitetura não foram reauditados, por não haver evidência de regressão. Nenhum código, teste ou biblioteca irmã foi alterado, e nenhuma tag, release ou publicação foi criada.

## Próximo passo

O SHA `0b3543a1f84d1192ef3f3a5f8c86427e98ed669b` pode seguir para a missão de publicação v0.1.0. O `CHANGELOG.md` ainda diz "Unreleased" e o `README.md` diz que não há versão estável; se forem atualizados antes da tag, que o commit mude só documentação e preserve a árvore de `src/`.
