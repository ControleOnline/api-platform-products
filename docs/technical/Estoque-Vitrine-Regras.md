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
- "Avise-me quando chegar": `POST /products/{id}/stock-alert` (público; `name`, `email` ou `phone`, `showcase` opcional) grava em `product_stock_alert`. `products:stock-alert:notify --domain=<t> [--company=N] [--dry-run]` dispara `ProductBackInStockEvent` e uma `Notification` para quem está logado quando o produto volta; os canais (e-mail/WhatsApp) escutam o evento.

## Jagunços
- Vitrine `shop` da loja: `settings.useStock = true`, `settings.showOutOfStock = true`.
- Vitrine do cardápio: `settings.useStock = false`.
- Config da empresa `product-sellable-inventory-ids` com os depósitos próprios (sem ML Full).
