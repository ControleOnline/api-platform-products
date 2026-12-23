# Estoque na vitrine e no cardápio (api-platform-products#75)

Cada regra tem um padrão e uma exceção por produto. A exceção do produto (coluna `NULL` = herda) vale no lugar do padrão.

| Regra | Padrão | Exceção por produto | Se nada estiver definido |
|---|---|---|---|
| Usar estoque | loja: `settings.useStock` da vitrine (`product_showcase`, uma por `people_domain`) | `product.use_stock` | não usa (vale só ativo/inativo) |
| Vender sem estoque | empresa: config `product-sell-without-stock` (`1`/`0`) | `product.sell_without_stock` | não vende |
| Exibir sem estoque | loja: `settings.showOutOfStock` da vitrine | `product.show_out_of_stock` | exibe |

Sem controle de estoque vale só o status do produto (ativo aparece; inativo fica oculto).

## Saldo vendável
Soma de `available + purchases + transit - sales` por local. Locais que contam, em ordem:
1. locais ligados à vitrine (`product_showcase_inventory`, api-platform-products#25);
2. config da empresa `product-sellable-inventory-ids` (JSON, ex. `[3,7]`);
3. todos os locais próprios da empresa.
Fulfillment de marketplace (ML Full, `Inventory::isFulfillment()`) nunca conta.

## Comportamento
- Catálogo (`/product-showcases/catalog`): cada produto traz `stock` com `useStock`, `sellWithoutStock`, `showOutOfStock`, `available`, `outOfStock`, `purchasable`, `notifyWhenAvailable`. Produto sem saldo, que não pode ser vendido sem estoque e não é exibido, sai da lista.
- Carrinho/pedido de venda: `ProductShowcaseCatalogService::assertOrderStock` recusa a compra quando o item não é comprável. Sem regra explícita (nem `useStock` na loja nem `use_stock` no produto) segue a checagem antiga do item de vitrine.
- "Avise-me quando chegar": não tem tabela própria; o pedido é um registro da tabela `integration` (fila de trabalho do projeto) e quem processa é o Symfony Messenger, pelo mesmo caminho das outras integrações (`IntegrationService::executeIntegration`).
  1. `POST /products/{id}/stock-alert` (público; `name`, `email` ou `phone`, `showcase` opcional) grava em `integration` com `queue_name = ProductStockAlert`, empresa em `people_id`, status `pending / waiting stock` e o pedido no `body` (JSON: empresa, produto, vitrine, pessoa, nome, e-mail, telefone). O worker de fallback só lê `open`, então o registro espera parado.
  2. Quando entra estoque (ou o produto muda), `ProductStockAlertListener` (Doctrine `onFlush`/`postFlush` em `ProductInventory` e `Product`) pede a `ProductStockAlertService::releaseForProducts` os registros daquele produto que voltaram a ser vendáveis: passam para `open` e vão para a fila do Messenger (`SendIntegrationMessage`).
  3. O handler do Messenger chama `ProductStockAlertService::integrate`: envia o **e-mail** "voltou ao estoque", cria a `Notification` (se o cliente está logado), dispara `ProductBackInStockEvent` e apaga o registro de `integration`.
     - E-mail: usa o `App\Service\EmailService::sendMessage` do sistema (o mesmo da recuperação de senha e da verificação de conta; remetente e transporte vêm do `MAILER_*` do ambiente, não há remetente por empresa). Destinatário: e-mail do pedido (`body.email`); se vazio, o e-mail cadastrado da pessoa logada; sem e-mail, só a `Notification`.
     - Assunto: `<produto> voltou ao estoque - <empresa>`. Corpo em português (HTML escapado) com o nome do produto, o link `https://<domínio da vitrine>/shop/product/<id>` (domínio da vitrine do pedido, ou de outra vitrine ativa da empresa; sem domínio, sem link) e o nome da empresa na assinatura.
     - Falha no envio: a exceção sobe, nada é gravado (sem `Notification`/evento) e o registro fica em `integration`; `IntegrationService::handleRetryableFailure` recoloca na fila com atraso, no máximo `MAX_RETRIES` vezes, e depois deixa o registro em `pending / error`. Sem laço infinito. Se o produto esgotou de novo antes do worker rodar, o pedido volta para `waiting stock`.
  Não há comando nem worker próprio (o antigo `products:stock-alert:notify` e a tabela `product_stock_alert` foram removidos; a migration `Version20261222140000` faz `DROP TABLE IF EXISTS product_stock_alert`).

## Jagunços
- Vitrine `shop` da loja: `settings.useStock = true`, `settings.showOutOfStock = true`.
- Vitrine do cardápio: `settings.useStock = false`.
- Config da empresa `product-sellable-inventory-ids` com os depósitos próprios (sem ML Full).
