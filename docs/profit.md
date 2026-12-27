# Profit report

A management report of what the shop really earns: **Profit** in the admin panel. It is not bookkeeping and no tax report.

## Purchase cost

- Enter the purchase price when you put goods on stock (**Stock**): adding quantity keeps a weighted average (10 pieces at 100 and 10 at 120 give 110); setting the quantity replaces the cost.
- It can also be set in the product form (also per variant) or with the `cost` column of the CSV import.
- A product without a purchase price has an **unknown** cost, not zero: its revenue is shown, but it is not part of the profit.
- The cost of an order line is fixed when the order is shipped; changing the cost later does not change past orders. Orders shipped before version 1.1.0 have no cost.

## What is counted

| Figure | Rule |
|---|---|
| Gross revenue | Goods of shipped orders, on the date of shipment, without tax and after discounts. |
| Refunds | Money refunded (on the date of the refund) and the rest of the revenue of a returned order. |
| COGS | Purchase cost of the shipped goods; a return takes it back. |
| Gross profit | Net revenue minus COGS, for goods with a known cost. |
| Expenses | What you enter under **Profit → Expenses** (advertising, rent, packaging...). |
| Net profit | Gross profit minus expenses. |

Delivery paid by buyers is shown apart and is not part of the profit. The report has a chart by day or month, the ten most profitable and the loss-making products, a comparison with the previous period and a CSV export.

## Currency

Everything is shown in the current currency of the shop. After the shop currency was changed, older amounts are converted with the rates of those changes. If a currency was only renamed (no rate), the report asks for the rate and leaves those amounts out until you give it.

## Payments

Money taken outside the shop (cash on delivery, bank transfer) can be recorded with **Mark as paid** in the order window. A wrong mark can be removed. Refunds of such payments cannot be recorded yet.

## For developers

See [Hooks and slots](hooks-and-slots.md): `payment.paid`, `payment.unpaid`, `payment.refunded` and `ProfitReportService::order()`.
