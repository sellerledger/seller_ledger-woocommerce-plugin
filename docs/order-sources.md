# Order sources

The seller chooses which WooCommerce orders the plugin sends to Seller Ledger, by where each order
came from. Changing that choice removes the orders that are no longer chosen from Seller Ledger,
and re-sends the ones chosen again. Everything happens in the plugin. Seller Ledger needs no
change.

## Why

Some stores hold orders that were not sold through them:
- A multichannel tool copies eBay, Amazon or Shopify orders into WooCommerce to manage stock or
  shipping.
- A migration from Shopify imports the old store's order history.

Seller Ledger already imports those orders from the seller's eBay, Amazon or Shopify connection,
so the plugin sends each one a second time.

In one store connected on 0.2.0, 103 of 348 orders were paid with `shopify_payments`. All 103 had
a sale with the same amount within three days on the seller's Shopify connection. Another 62 were
paid with `amazon` and 4 with `ebay_payments`. Each of those orders also lands in a clearing
account under the store, for a processor whose settlements never come through the plugin, so the
balance never clears.

## What a source is

WooCommerce records two things on every order that say where it came from.

**Created by** is the order's `created_via`:

| Value | Shown as |
|---|---|
| `checkout` | Store checkout |
| `store-api` | Store checkout (block checkout) |
| `admin` | Added in WooCommerce |
| `rest-api` | Added through the WooCommerce REST API |
| empty | Not recorded |
| anything else | The value itself, e.g. "Created by: codisto" |

A tool that creates orders through the REST API or `wc_create_order` sets whatever value it
passes.

**Paid with** is the order's payment method. Each one is shown by its title, with its id, for
example "Shopify Payments (`shopify_payments`)".

An order is sent only when both its Created by and its Paid with are selected. Both lists
are needed because neither field catches every case on its own:
- A migration tool can leave `created_via` empty or set it to `rest-api`, the same value as
  genuine API orders. The original channel's payment method is still on the order.
- A sync tool can use one payment method for every channel. Its `created_via` still names the
  tool.

**Everything is selected by default.** On install and on upgrade the plugin sends exactly what
0.2.0 sent, until the seller changes the selection.

**WooPayments stays selected.** The WooPayments sync sends each payment to the WooPayments
connection, and every payout is reconciled against all its payments. If a WooPayments-paid order
were left out, its payment would still arrive with no order to clear, and the payout total would
no longer match. A WooPayments payment can only come from this store's checkout anyway. So the
"Paid with WooPayments" box is checked and disabled, with the reason beside it, and a
WooPayments-paid order is sent whatever its Created by.

## Screen

A new **Order sources** section on the plugin's Seller Ledger tab, next to Settings and
Transactions, shown while connected. It has two tables, Created by and Paid with. Each row has:
- a checkbox;
- the label;
- how many paid orders in the sync window have that value;
- the first and last order date;
- how many of those orders are in Seller Ledger now.

Counts come from one grouped query over the orders in the sync window with the statuses the
backfill reads (`processing`, `on-hold`, `completed`, `refunded`). The query runs against HPOS or
posts storage, whichever the store uses.

A row whose payment method id names another sales channel gets a line beneath it: "These may be
sales Seller Ledger already imports from your eBay connection." This covers `shopify_payments`,
`shop_pay*`, `amazon*` except `amazon_pay`, `ebay*`, `etsy*`, `walmart*`, `tiktok*` and
`whatnot*`. The line informs only. Nothing is unchecked for the seller.

Saving shows what will change before it runs: "212 orders will be removed from Seller Ledger.
40 will be sent." The seller confirms, or cancels and nothing changes.

## Changing the selection

The selection is stored in the plugin's options. It survives disconnecting and reconnecting.

On save, the plugin compares the old selection with the new one.

**Values that were unselected.**
- An Action Scheduler job, `sellerledger_remove_source`, pages through the orders in the sync
  window that are now excluded, 100 per run. Each run schedules the next, the same way
  `sellerledger_backfill` does.
- For each order it calls the existing `deleteOrder`, and `deleteRefund` for each of the order's
  refunds.
- A 404 means the order was never in Seller Ledger, and counts as done.
- Any other error leaves the order's queue row in `error` with the message, and the next run
  retries it.
- On success:
  - the queue row becomes `excluded`;
  - the order gets a note: "Removed from Seller Ledger: orders paid with Shopify Payments are not
    sent."
- Seller Ledger's delete endpoint removes the sale, its payments and its refunds, takes them out
  of the clearing account, and re-checks the payout they were in.

**Values that were selected again.**
- The existing backfill runs over the sync window, limited to orders that match a re-selected
  value and now pass the rule.
- Their queue rows go back to `new` and sync as usual.

**If the seller changes the selection again before a job finishes,** the running job stops at
its next page. A new job starts from the latest selection.

**Progress** shows on the Order sources section, reusing the Transactions section's status line:
"Removing orders from Seller Ledger: 140 of 212."

## Orders from now on

- **New and updated orders:** `can_queue()` and `can_sync()` check the source. An excluded order
  is never queued.
- **Orders already queued:** an order queued before the selection changed, and excluded at sync
  time, is skipped and marked `excluded`.
- **An order whose payment method changes later:** it follows the rule on its next update. If it
  is now excluded and already in Seller Ledger, it is deleted the same way.
- **Refunds:** a refund follows its parent order. A refund of an excluded order is not sent.

## Tests

PHPUnit, in the plugin's existing `tests/`:
- **The rule:** each Created by and Paid with combination, empty `created_via`, and WooPayments
  always sent.
- **Selection change:** unselecting schedules the removal job and selecting again schedules the
  backfill. Saving an unchanged selection schedules nothing.
- **Removal job:** it deletes the order and its refunds, treats a 404 as done, keeps other errors
  for retry, and pages.
- **Queue:** excluded orders are never queued, and an order already queued but excluded at sync
  time is skipped.

QA on wp-env against a stage:
1. Create orders with `checkout`, `admin` and a custom `created_via`, paid through Stripe, cash on
   delivery and a gateway id of `shopify_payments`. Sync them.
2. Uncheck `shopify_payments`. The orders leave Seller Ledger, and the store's Shopify Payments
   Clearing balance goes to zero.
3. Check it again. They come back.

## Release

Version 0.3.0. Bump `Version:`, `Stable tag:` and the changelog, merge, push the `0.3.0` tag, and
approve the WordPress.org deploy.

## Open questions

1. **The other-channel line.** Is it the right nudge, or should a store with such payment methods
   also get an admin notice outside the plugin's tab?
2. **PayPal and manual orders copied from Shopify.** The Paid with list cannot tell them from real
   checkout orders when `created_via` is also the same. In the store above, 51 of 70 PayPal orders
   and 45 of 54 manual orders matched Shopify sales. Is that left to the seller, through the
   Created by list or by deleting orders one at a time in Seller Ledger? Or do we add a date cutoff
   ("send orders from this date on") as a third control?
3. **Leaving out WooPayments.** Never allowed, as specced, or allowed with a warning that its
   payouts will not reconcile?
