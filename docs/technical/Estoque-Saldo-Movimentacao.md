# Estoque — movimentação do saldo (disponível) por status do pedido

Issue: api-platform-products#87. Complementa os contadores de #84 (`sales`/`purchases`/`transit`).

## Regra

`product_inventory.available` passa a ser movido pela aplicação quando o pedido **fecha** (`status.real_status = closed`) e estornado uma vez quando é **cancelado** (`canceled`):

| Tipo (`orders.order_type`) | Ao fechar | Ao cancelar (se moveu) |
| --- | --- | --- |
| `purchase` (compra recebida) | `+qtd` no `in_inventory` do item | desfaz |
| `sale` fora do Mercado Livre (balcão/loja/PDV) | `−qtd` no `out_inventory` | desfaz |
| `loss` (perda/ajuste) | `−qtd` no `out_inventory` | desfaz |
| `transfer` | `−qtd` no origem (`out_inventory`) e `+qtd` no destino (`in_inventory`) | desfaz |

Pedidos `open`/`pending` não mexem no saldo (a transferência aberta já aparece em `transit`, #84).

Ficam de fora: pedidos `app = MercadoLivre` e itens já marcados pela integração (`MercadoLivre/stock_out_inventory`) — o `MercadoLivreStockService` continua dono desses —, compras estimadas antigas (`app = EstimatedPurchase`, não são mais geradas), itens filhos (`order_product_id` preenchido), produtos `service` e itens sem estoque no lado que move (contados em `skipped_no_inventory`).

## Idempotência

Marcadores em `extra_data` da `OrderProduct` (contexto `StockMovement`):

- `stock_moved`: JSON `{"moves":[{"inventory":18,"delta":3}],"at":"…"}` gravado na mesma transação da atualização do saldo;
- `stock_reverted`: data do estorno. O estorno usa os estoques e quantidades gravados em `stock_moved`, mesmo se o item mudou depois.

## Gatilhos

- `StockMovementListener` (onFlush/postFlush): pedidos cuja **mudança de status** foi gravada e **itens novos**. Editar um pedido antigo já fechado não move nada (histórico só pelo comando).
- `products:inventory:movements --domain=… [--company=ID] (--since=YYYY-MM-DD|all | --order=ID,ID) [--dry-run]`: reprocessa histórico; rode sempre com `--dry-run` antes.

## Atenção

A tela Saldos (ui-products, "Movimentar → Perda") hoje grava o saldo direto e cria o pedido `loss` como **pendente**; por isso não há baixa dupla. Se essa tela passar a fechar o pedido de perda, ela deve parar de gravar o saldo direto.
