# GT-FRAMEWORK-017-AUDIT — DataLayer 0.2.0 e Persistence 0.2.0

**Retomada**
- Feito e provado: auditoria independente dos dois candidatos; defeito numérico de `FakeData::float()` corrigido e regressado.
- Decisões: nenhuma dependência `@dev` foi removida antes de DataLayer 0.2.0 existir; nenhum banco local não isolado foi acessado.
- Bloqueio: Persistence não pode ser publicada até DataLayer 0.2.0 estar estável e sua dependência VCS/`@dev` ser removida.
- Próximo passo: a missão de release deve atualizar o requisito/lock de Persistence e homologar o pacote estável por Composer.

## Veredito

- **DataLayer 0.2.0 — APROVADO PARA RELEASE.** A auditoria não encontrou defeitos corrigíveis pendentes no candidato. A API anterior foi preservada; recursos novos são aditivos.
- **Persistence 0.2.0 — APROVADO TECNICAMENTE, COM GATE DE DISTRIBUIÇÃO.** Um defeito em limites numéricos de `FakeData::float()` foi corrigido no SHA abaixo e coberto por regressão. O pacote ainda declara DataLayer `^0.2.0@dev` e um repositório VCS, como exigido pela sequência de lançamento. Antes da publicação, após DataLayer 0.2.0 estar estável, a missão de release deve remover VCS e `@dev`, atualizar o lock e repetir a homologação Composer estável.

Nenhuma tag, GitHub Release ou publicação Packagist foi criada.

## SHAs e CI

| Pacote | SHA funcional auditado | CI correspondente |
|---|---|---|
| DataLayer | `e6f055279ce6b9a38ccc15c01664660aeea945b4` | [50869201457](https://github.com/gouveatech/datalayer/actions/runs/50869201457) — 18/18 jobs verdes |
| Persistence, candidato inicial | `108d7cc261a132bf0dc315973611b1b7d66150c8` | [50870189139](https://github.com/gouveatech/persistence/actions/runs/50870189139) — 18/18 jobs verdes |
| Persistence, correção auditada | `04f28f48c58722a0d9bc8a0b787b22ea6e6ddabe` | [50888943551](https://github.com/gouveatech/persistence/actions/runs/50888943551) — 18/18 jobs verdes |

As execuções foram conferidas contra os SHAs indicados. A matriz verde cobre PHP 8.1–8.5 em Ubuntu e Windows, consumidores Composer, Code Audit/git-meta e integrações reais com MySQL 8.4 e PostgreSQL 17. SQLite é exercitado nos testes locais e de CI.

## Achado e correção

`FakeData::float()` multiplicava limites finitos por `10 ** $decimals` e os convertia para inteiros sem validar transbordamento. Valores como `1.0e20` e `PHP_FLOAT_MAX` emitiam warnings de conversão e podiam ser convertidos em números sem relação com o intervalo pedido. Isso violava a validação de limites da fábrica.

A implementação agora verifica se os limites escalados são finitos e representáveis pelo amostrador inteiro antes de chamar `ceil()`, `floor()` ou converter para `int`; entradas fora da faixa lançam `FactoryException` sem warning. A regressão `test_float_rejects_scaled_bounds_outside_the_integer_sampler_without_warnings` cobre os dois casos.

Commit corretivo: `04f28f48c58722a0d9bc8a0b787b22ea6e6ddabe` (`fix(factory): reject overflowing float bounds`). Não foram encontrados outros defeitos corrigíveis nos caminhos auditados.

## Cobertura independente

### DataLayer

- Revisados bindings, aliases, identificadores, joins, agrupamentos AND/OR, `GROUP BY`, `HAVING`, contagem/paginação agrupada, locks, diferenças de dialetos, update count e compatibilidade da API 0.1.
- Identificadores passam por validação/quoting; valores seguem bindings. Operações `UPDATE`/`DELETE` recusam joins, agrupamento, alias e ausência de `WHERE`. `FOR UPDATE` exige transação; SQLite recusa row locks e o dialect restringe os recursos explicitamente.
- A API 0.1 permanece utilizável: `Connection::table()` conserva o argumento original e adiciona apenas alias opcional; as novas capacidades são aditivas. O relatório de implementação registra também que a suíte Persistence 0.1 inalterada passou contra DataLayer 0.2. O manifesto público de Persistence 0.1 ainda restringe Composer a DataLayer `^0.1.0`; isso é uma restrição de resolução declarada, não uma alteração incompatível do código antigo.

### Persistence

- Revisados savepoints aninhados, callbacks `afterCommit()`, descarte após rollback/retry, deadlock/serialization retry, SchemaBuilder e diferenças de DDL, batches e locks de migration, seeders/ciclos, factories e escopos de conexão.
- Os testes cobrem callback apenas após commit confirmado, callback de nível revertido descartado, falha de callback após commit representada por `AfterCommitException`, retry de deadlock entre processos, concorrência de migrations e rollback parcial de DDL. O CI usa bancos de teste isolados.
- O commit do banco pode ter resultado indeterminado quando a conexão cai durante a confirmação: o servidor pode ter efetivado a transação sem o cliente receber a confirmação. A biblioteca não promete exactly-once nessa falha de transporte; consumidores devem tratar o resultado como indeterminado e usar idempotência/reconciliação. Quando o commit é confirmado e um callback falha, `AfterCommitException` identifica claramente que os dados já foram commitados.
- Integrações com Core, Multitenant, MVC, HTTP e BrazilianData são exercitadas pela suíte/consumidor do candidato. Persistência por tenant continua dependendo do mapeamento explícito do consumidor para conexão; não há promessa de isolamento automático de consultas.

## Verificações locais

Executadas em PHP 8.5.13. As variáveis locais de DSN para MySQL/PostgreSQL foram removidas somente no processo de teste para não tocar em bancos cuja natureza isolada não foi comprovada. Não houve acesso a dados de produção nem criação de banco persistente.

| Pacote | Resultado local |
|---|---|
| DataLayer | Composer strict válido; lint de 36 arquivos; 82 testes/339 asserções, 21 testes de servidor pulados; PHPStan sem erros; Composer audit online sem advisories; consumidor ZIP aprovado e 9 exemplos distribuídos executados. |
| Persistence corrigida | Composer strict válido; lint de 69 arquivos; 78 testes/9.854 asserções, 20 testes de servidor pulados; PHPStan sem erros; Composer audit online sem advisories; demos integration, MVC e data aprovados; consumidor ZIP aprovado com 3 exemplos distribuídos. |

Os testes pulados localmente são cobertos na matriz CI com MySQL/PostgreSQL reais e não representam falhas. O consumidor Composer da Persistence usou a distribuição ZIP criada por `git archive` e instalou DataLayer candidato via `dev-main`/VCS, conforme a sequência temporária aprovada; o consumidor de release estável continua sendo gate da missão de publicação.

## Governança e distribuição

- Code Audit `scan --changed`: zero achados para a correção.
- Code Audit `git-meta`: zero achados no commit corretivo.
- Git guard permaneceu ativo; autoria do commit corretivo é Angelo Gouvea.
- As distribuições ZIP foram testadas em consumidor temporário fora dos checkouts. Nenhum arquivo `vendor`, teste, script de desenvolvimento ou relatório de missão foi necessário ao runtime instalado.
- DataLayer não possui dependência de runtime. Persistence mantém dependências públicas estáveis para Core, HTTP, MVC e BrazilianData; DataLayer candidato é a única exceção temporária de estabilidade.

## Limitações legítimas

- MySQL confirma DDL implicitamente e pode deixar alterações anteriores de uma migration aplicadas se uma instrução posterior falhar; o relatório e os testes não prometem rollback de DDL que o banco não oferece.
- SQLite não fornece row locks por linha; o pacote recusa `FOR UPDATE` nesse driver. Restrições de tipos, tamanho de texto e precisão numérica do SQLite também diferem dos servidores SQL.
- Uma conexão perdida durante o `COMMIT` não permite distinguir com certeza commit efetivado de rollback pelo lado do cliente.

## Estado final

Persistem apenas etapas fora desta auditoria: publicar primeiro DataLayer 0.2.0 e depois ajustar/validar o requisito estável de Persistence 0.2.0 em sua missão de release. Nenhuma falha corrigível conhecida foi adiada. Os diretórios de produção e seus dados permaneceram intocados.
