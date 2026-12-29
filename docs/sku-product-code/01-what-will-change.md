# Product Code SKUs for New Products

**Date:** 22 December 2026
**Status:** Code is ready for testing. It is off in every store until you switch it on.

## 1. The problem

Today every SKU starts with the bin number the product had when the SKU was created:

`G08-K7XQ2M` = bin `G08` + random letters and numbers

When a product moves to another bin, its old SKUs still show the old bin.

**Real example:** the Blue Stylus Pen was in bin `Y01` and is now in `G08`. It has SKUs starting with both. `Y01` now belongs to a different product, a wireless headset. If an order arrives with an old `Y01-...` SKU and the system cannot find its listing, it can choose the headset instead of the pen.

## 2. The solution

**Only new products get the new SKU style. Products that already have a SKU stay as they are.**

For new products, the SKU will start with the **product code**. This is the product's ID number from Fonus, and it does not change when the bin changes.

Before creating a SKU, the system checks whether the product already has one:

| Product | SKU style | Example |
|---|---|---|
| Already has a SKU in any store | Stays on the bin style, also for new devices and new stores | `G08-K7XQ2M` |
| New, with no SKU anywhere | Product code style, in every store where the setting is on | `2600-K7XQ2M` |
| New, but has no product code | Bin style | `D29+Z35-K7XQ2M` |
| New, but its product code is the same as another product's bin | Bin style | `S51-K7XQ2M` |

If the new product `2600` later moves to another bin, its SKUs still start with `2600`.

**Avoiding mix-ups with number-only bins:** a few bins are plain numbers. For 22 current products, the product code is the same as another product's bin (for example, `579` is both). That is why the system checks for this before using a product code, as shown in the last row above. To keep it safe, please **avoid giving products new bins that are only numbers**.

## 3. What will change

1. **New products** use the product code in their SKUs, for both the main listing and each product + device combination.
2. **Both SKU styles work everywhere.** We checked the code for every place that reads a product from its SKU: order imports, shipment screens, labels, order search and the Shopify product import. All of them will be updated.
3. **Orders** are matched by the full SKU first. If that fails, the system uses the product code or, for old SKUs, the bin.
4. **Shipment screens and shipping labels** show the product's **current bin** for new-style SKUs, so the warehouse never has to look up a product code. Old SKUs show the bin from the SKU, as today.
5. **Order search by bin** also finds orders that have the new SKUs.
6. **Each store has its own setting** (store page > Sku Generation Type > "Product Code Instead of Bin (New Products Only)"), so we can start with one store and switch it off if needed.

## 4. What will not change

- **Existing products and their SKUs stay as they are.** Google and Meta treat a changed SKU as a new product, which means a new review and lost ad history.
- Bin numbers, and how you edit them.
- Product pages, prices, images and stock.
- The bin number shown in product titles and sent to Google as `custom_label_4`.

You will therefore see **both SKU styles** for a long time. This is expected.

**What this means for existing products:** in our local copy of the database, all 1,862 active products with a product code already have a SKU. None of them will change, so if one moves to another bin, its older SKUs will still show the old bin, including on labels.

## 5. Important: many products have no product code

Only products that come from Fonus have a product code. In our local copy of the database:

| Active products | Count |
|---|---|
| With a product code | 1,862 |
| Without a product code | 8,225 |
| Without a code, but with an active listing | 6,218 |

Many of those without a code are combos, such as `D29+Z35+A15`. We suggest that **new products without a code also use the bin style** for now, so the bin problem will remain for them.

## 6. How we will release it

1. Update orders, shipment screens and labels so they understand both SKU styles. Nothing visible changes yet.
2. Turn on the new style for **one store**. We suggest NevaWireless.
3. Add a new product there, then check its listing, the Google feed, an order and a printed label.
4. Turn it on for the other stores soon after. A new product listed first in a store that is still off gets a bin SKU, and then keeps that style.

**If something goes wrong:** we switch that store back. SKUs already created in the new style will keep working.

## 7. Decisions we need from you

1. Can new bins always include a letter, so they are never only numbers?
2. Can new products without a product code use the bin style for now?
3. Is NevaWireless the right store to start with?
4. Does anyone, or any other tool or spreadsheet, read the bin from the start of the SKU? Those would need to change too.
