# GT-FRAMEWORK-004-REAUDIT: auditoria independente da camada de persistência

## Decisão final

**REPROVADO COM BLOQUEADORES REPRODUZIDOS**

Dois bloqueadores, ambos nas migrações, ambos com correção de uma ou duas linhas. Nenhum afeta conexões, escopo, multitenancy, locks ou segurança. O restante do pacote passou nas provas adversariais. Os dois bloqueadores e as observações não bloqueadoras seguem consolidados abaixo, para uma única volta ao Capivara.

## SHAs examinados

| Item | SHA |
|---|---|
| Candidato de código | `d5734106e0db044f1d3545f7ce07b4ccc13b5f12` |
| Commit documental do Capivara | `68c6225bf5eb83051fd863d4b97fa2390633872e` |
| Commits entre os dois | `013fceb`, `89085ec`, `68c6225` |

`git diff --name-only d573410 68c6225` lista um único arquivo: `docs/mission/GT-FRAMEWORK-004.md`. O commit documental não alterou código, testes, `composer.json`, workflow nem exemplos. Todos os commits têm a identidade `Angelo Gouvea` (noreply) como autor e committer e nenhuma menção a coautoria ou assinatura de IA.

## Bloqueadores

### B1. Diretório de migrações com metacaractere de `glob` não descobre nada, e `migrate()` devolve sucesso

- **Arquivo e método:** `src/Migration/MigrationDiscoverer.php`, `discover()`, linha `glob($root . DIRECTORY_SEPARATOR . '*.php')`.
- **Condição:** o caminho absoluto do diretório contém `[`, `]`, `*` ou `?` (por exemplo `/srv/releases[1]/migrations`). O `glob()` interpreta o caminho como padrão.
- **Observado:** `discover()` devolve lista vazia sem erro. Num banco novo, `migrate()` retorna `[]` e o deploy segue como bem-sucedido sem aplicar nenhuma migração. Num banco com histórico, falha com `MissingMigrationException`, o que mascara a causa real.
- **Esperado:** descobrir os arquivos do diretório configurado ou falhar com `MigrationDiscoveryException`.
- **Impacto:** esquema não aplicado com relato de sucesso. A probabilidade é baixa; a gravidade, por ser silenciosa, justifica o bloqueio.
- **Reprodução mínima** (8.1.25 e 8.5.5, Windows):

```php
$dir = sys_get_temp_dir() . '/gt-b1/releases[1]/migrations'; mkdir($dir, 0777, true);
file_put_contents("$dir/20261218000100_create_notes.php", '<?php return new class implements GouveaTech\Persistence\Migration\MigrationInterface { public function up(GouveaTech\DataLayer\Connection $c): void {} public function down(GouveaTech\DataLayer\Connection $c): void {} };');
echo count((new GouveaTech\Persistence\Migration\MigrationDiscoverer())->discover($dir)); // 0, esperado 1
```

- **Correção mínima:** trocar `glob()` por `new \FilesystemIterator($root, FilesystemIterator::SKIP_DOTS)` (ou `scandir`) filtrando por extensão `.php`, e tratar falha de leitura como `MigrationDiscoveryException`. Teste: o caso acima, mais um diretório com `*` ou `?` onde o sistema permitir.

### B2. `rollbackLast()` pode desfazer a migração errada quando a ordenação do banco difere da ordenação do PHP

- **Arquivo e método:** `src/Migration/MigrationRunner.php`, `appliedMigrations()` (`ORDER BY migration_id`) e `rollbackLast()` (`array_key_last($applied)`).
- **Condição:** banco MySQL/MariaDB com collation não binária (por exemplo `utf8mb4_unicode_ci`, comum) e duas migrações com o mesmo timestamp de 14 dígitos cujas descrições diferem entre `_` e um dígito (`..._a1` e `..._a_`). O `migrate()` aplica na ordem de `strcmp` do PHP; o `ORDER BY` da collation inverte `_` e dígito.
- **Observado** (MariaDB 10.4, `utf8mb4_unicode_ci`): aplicadas `20261218060101_a1` e depois `20261218060101_a_`; `ORDER BY` devolve `a_` antes de `a1`; `rollbackLast()` executou o `down()` de `20261218060101_a1`, que não era a última aplicada.
- **Esperado:** desfazer a última migração na mesma ordem em que `migrate()` aplica.
- **Impacto:** execução do `down()` de uma migração diferente da pretendida, que pode apagar tabelas com dados. A precondição (mesmo segundo e descrições próximas) é rara; o efeito é destrutivo. Em SQLite (binário) e na collation `latin1_swedish_ci` não reproduz; no MySQL 8.4 com `utf8mb4_0900_ai_ci` não foi possível testar localmente, e a diferença de ordenação entre `_` e dígitos se aplica a collations Unicode em geral.
- **Correção mínima:** ordenar em PHP com `strcmp` depois de ler as linhas (`ksort($applied, SORT_STRING)`), ou usar `ORDER BY migration_id COLLATE utf8mb4_bin` no MySQL. A primeira é independente de driver. Teste: o caso acima em banco `utf8mb4_unicode_ci`, afirmando que `rollbackLast()` devolve o ID descoberto por último.
- **Teste reproduzível:** criar as duas migrações, `migrate()`, comparar `rollbackLast()` com `end($idsDescobertos)`.

## Não bloqueadores

| # | Tema | Evidência | Recomendação |
|---|---|---|---|
| N1 | **Falha parcial em MySQL não deixa marca.** Uma migração que faz DDL/DML e depois falha não grava histórico nem estado de falha; cada nova tentativa repete o `up()` do início. | Sonda: `CREATE TABLE IF NOT EXISTS` + `INSERT` de semente + `CREATE TABLE` com FK inválida. Três execuções: três falhas com a mesma mensagem, 3 linhas de semente, histórico vazio, lock livre. | Está documentado no README ("inspect and reconcile before retrying") e é o padrão de Laravel, Phinx e Doctrine. Para 0.2: gravar marca de "em andamento" antes do `up()`, ou recusar nova execução enquanto o estado não for reconciliado. Orientar autores a escrever `up()` idempotente. |
| N2 | **`require` sem controle de reentrada.** Arquivo de migração que declara classe nomeada causa `Fatal error: Cannot declare class` (não capturável) na segunda chamada de `migrate()` ou `rollbackLast()` no mesmo processo. | Sonda: `discover()` duas vezes sobre um arquivo com `final class NamedMig implements MigrationInterface`. | Documentar que o arquivo deve retornar `new class`, ou carregar cada arquivo uma vez por instância do discoverer. O README mostra só classe anônima, sem declarar a exigência. |
| N3 | **Arquivos válidos são executados antes da rejeição de um nome inválido.** O `require` ocorre dentro do laço; um `zz_bad.php` posterior só é rejeitado depois que os anteriores já rodaram. | Sonda: arquivo válido gravou marca antes da exceção. | Validar todos os nomes antes de carregar qualquer arquivo. Não é falha de segurança: o diretório é código confiável e assim está documentado. |
| N4 | **Semântica de `rollbackLast()` diverge do texto.** O README diz "most recently applied"; o código desfaz a de maior versão. Aplicada fora de ordem (migração antiga chegando depois), a desfeita é a de maior ID, não a aplicada por último. | Sonda: aplicadas `01`, `03`; depois entra `02` e é aplicada; `rollbackLast()` devolve `03`. | Corrigir o texto para "highest applied version" ou ordenar por `applied_at`. |
| N5 | **Lock do MySQL é do servidor, não do schema.** Migração do banco A bloqueia a do banco B no mesmo servidor. | Sonda: A migrando por 3 s; B com timeout 0 recebe `MigrationLockException` em 0,01 s. | Documentado no README. Para multitenancy com um banco por tenant, incluir `DATABASE()` (ou seu hash, limite de 64 caracteres) no nome do lock. |
| N6 | **Credenciais em `var_export` e `serialize`.** `PersistenceServiceProvider` e `ConnectionFactory` guardam `ConnectionConfig` e não bloqueiam `serialize`/`var_export`, que expõem a senha. `var_dump`, `print_r` e `json_encode` não expõem. | Sonda com senha sentinela. | A causa é o `ConnectionConfig` do DataLayer (aprovado, fora de escopo). No Persistence, `__serialize` que lança exceção, como no container do Core, é barato. |
| N7 | **Senha no rastreamento da exceção encadeada em PHP 8.1.** Com `zend.exception_ignore_args=0`, a exceção anterior do PDO carrega a senha nos argumentos do `PDO::__construct`. A mensagem pública `Unable to connect to the database.` não carrega. | Sonda com senha errada sentinela. | Origem no DataLayer e no PHP 8.1. O README já manda não expor exceções anteriores nem rastreamentos. Sem ação no Persistence. |
| N8 | **Falha do `RELEASE_LOCK` substitui a exceção da migração.** Se a conexão cair durante o `up()`, quem recebe `MigrationLockException` perde a causa na superfície (a anterior fica encadeada). | Sonda com `KILL` da própria conexão. | Aceitável; o lock é liberado pelo servidor ao fechar a sessão (confirmado com `IS_FREE_LOCK`). |
| N9 | **Lacuna de testes.** Não há teste de symlink, de traversal, de collation nem de concorrência real entre processos. | Revisão de `tests/`. | Acrescentar os testes de B1 e B2 e um de symlink em Linux. |
| N10 | **`MigrationExecutionException` não informa quais migrações do lote já foram gravadas** quando a N-ésima falha em MySQL. | Revisão do código. | Melhoria para 0.2. |

## O que foi verificado e passou

**Conexões.**
- Carga preguiçosa: boot e resolução do `ConnectionRegistry` não criam arquivo SQLite nem sessão MySQL; só `connection()` abre.
- Escopo: registro único por unidade de trabalho; dois escopos ou duas Fibers têm registros e conexões distintos; resolver fora de escopo lança `ScopeNotActiveException`.
- Limpeza: ao fechar o escopo, também quando ele lança exceção, o objeto é liberado e a sessão MySQL some de `information_schema.processlist`. Referência retida pelo chamador mantém a sessão, como o README diz.
- Falhas: conexão inexistente lança `UnknownConnectionException`; falha de abertura não é guardada em cache; uso após fechar lança `ConnectionRegistryClosedException`. Nenhuma mensagem pública traz DSN, senha ou usuário.

**Migrações (SQLite e MariaDB real).**
- Ordem determinística, `migrate()` repetido sem efeito, SHA-256 de arquivo alterado recusado, arquivo removido recusado, linha de histórico órfã recusada, checksum malformado recusado, nome fora do padrão recusado.
- SQLite: `BEGIN IMMEDIATE` com `busy_timeout`; falha em `up()` desfaz DDL e histórico; três processos sobre o mesmo arquivo: um aplicou, outro esperou e viu aplicado, o de timeout 0 recebeu `MigrationLockException`; 150 mil linhas inseridas uma vez; `DataLayer::transaction()` dentro de `up()` falha com mensagem segura (aninhamento não suportado, documentado).
- MySQL: quatro processos simultâneos, a migração roda uma vez (1 linha, 1 histórico, os outros três veem `applied=[]`); lock liberado depois de falha de `up()`, de checksum e de conexão morta; falha de `down()` no meio mantém a linha de histórico e a segunda tentativa informa o mesmo erro, sem apagar o registro.
- Tabela de controle: nome constante, sempre por `quoteIdentifier`; nenhum identificador vem do chamador.
- Diretório: nomes validados por expressão ancorada, `realpath` com prefixo, rejeição de link simbólico e de data inválida. **Não testado:** symlink e junction reais, porque a máquina não concede o privilégio de criar links; vale só a leitura do código.
- Nenhuma execução de DDL em requisição HTTP: `migrate()` só aparece em `bin/demo.php`.

**Multitenancy.**
- `TenantConnectionResolver` implementa o contrato publicado (`connectionFor(TenantContext): object`, retorno `Connection` covariante). IDs tipados `integer:42` e `text:42` apontam para conexões distintas; `ACME` não casa com `acme`; ID inteiro de 128 dígitos é aceito e inexistente é recusado sem eco do ID. Mapas inválidos (`integer:042`, chave numérica, espaço, 129 caracteres, quebra de linha, conexão desconhecida) são rejeitados na construção. Os limites do regex coincidem com os de `TenantId`.
- Registro fechado impede o uso do resolver. `__debugInfo` oculta o mapa.
- README e SECURITY declaram que a seleção de conexão não filtra linhas e que o filtro por `company_id` é responsabilidade da aplicação. Nenhuma promessa de isolamento automático.

## Qualidade reproduzida

| Verificação | Resultado |
|---|---|
| `composer validate --strict` | válido |
| `composer audit --locked` | sem avisos |
| Lint | 30 arquivos |
| PHPUnit (SQLite, PHP 8.1.25) | 18 testes, 42 asserções, 4 ignorados (MySQL) |
| PHPUnit com MariaDB isolado, PHP 8.1, 8.2, 8.3, 8.4, 8.5 | 18 testes, 53 asserções em cada versão |
| PHPStan | sem erros |
| Quick Start e demo MVC | corretos em 8.1 e 8.5 |
| Consumidor independente: clone novo no SHA `d573410`, `composer install` do Packagist, demos em 8.1.25 e 8.5.5 | correto |
| Code Audit `scan` | 42 arquivos, 0 achados |
| `git-meta` | 0 achados |
| Licença | MIT, `Copyright (c) 2026 Angelo Gouvea` |
| Dependências | Core, DataLayer, HTTP, MVC e Multitenant em `v0.1.0`, `composer.lock` sem `repositories` locais |
| CI `50279902691` (head `89085ec`) | 15/15 jobs |
| CI `50280402248` (head `68c6225`) | 15/15 jobs |
| Tags, GitHub Releases, Packagist | nenhum; Packagist responde 404 |

## Limitações desta auditoria

- O MySQL real disponível foi **MariaDB 10.4.32**, em instância isolada (diretório temporário, porta 33907, banco `*_test`). O banco de desenvolvimento na porta 3306 não foi tocado. A CI cobre MySQL 8.4; o comportamento de collation `utf8mb4_0900_ai_ci` e de `GET_LOCK` no 8.4 não foi reproduzido localmente.
- Não rodei Linux local, PHP-FPM nem carga. Os testes sem MySQL no Windows cobrem o SQLite.
- Não repeti milhares de execuções redundantes; priorizei casos adversariais.
- Sondas ficaram em diretório temporário fora do repositório; nenhum arquivo de `src/`, `tests/`, `composer.json` ou exemplos foi alterado.

## Lista consolidada de correções mínimas

1. **B1:** substituir `glob()` por iteração de diretório em `MigrationDiscoverer::discover()` e acrescentar teste com `[` no caminho.
2. **B2:** ordenar as migrações aplicadas em PHP por `strcmp` (`ksort($applied, SORT_STRING)`) em `appliedMigrations()` e acrescentar teste com `utf8mb4_unicode_ci`.

Os itens N1 a N10 podem seguir para versões posteriores. Recomendo ao menos corrigir o texto de N2 e N4 junto com os bloqueadores, por serem só documentação. Depois da correção, reauditar apenas B1, B2 e a ausência de regressão em `src/Migration/`.

Nenhuma tag, release ou publicação no Packagist foi criada. Nenhum código de produção foi modificado nesta missão.
