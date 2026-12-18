# WooCommerce delivery-zone setup and acceptance

This guide configures the delivery rules for one Nepal-based shop. Gshoping reads WooCommerce shipping zones and methods; it does not invent delivery rates or automatically onboard a courier. The shop owner must supply the actual service areas, prices, thresholds and courier agreements.

## 1. Confirm the store base

1. In WordPress Admin, open **WooCommerce → Settings → General**.
2. Confirm the legal shop address and **Selling location(s)** / **Shipping location(s)** match the business decision.
3. Confirm the store currency is NPR and the base country is Nepal.
4. Save only after the owner has confirmed the address and service area. Do not use the owner's current residence as the shop address unless it is actually the registered business address.

## 2. Create zones from narrowest to broadest

1. Open **WooCommerce → Settings → Shipping → Shipping zones**.
2. Add a zone for each real delivery area the shop serves. Use clear names such as the actual city/municipality, nearby service area, or a province-wide area only when the courier really serves it.
3. Add location rules using the most reliable location data available: country, state/province, city or verified postcodes. Confirm the exact codes accepted by the installed WooCommerce country data and the courier. Do not assume every Nepal address has a usable postcode.
4. Arrange overlapping zones from the most specific area to the broader area. WooCommerce uses the first matching zone; a customer is not charged by combining multiple zones.
5. Keep each area in only one intended matching zone where possible. Avoid a broad Nepal-wide zone above city-specific rates if city rates should take precedence.

## 3. Add only real delivery methods and rates

For each zone, choose **Add shipping method** and configure only services the shop can actually provide.

- **Flat rate:** enter the agreed NPR charge. Confirm whether the amount is per order, per item, or based on shipping class. Do not copy a sample amount into production.
- **Free shipping:** set the real eligibility rule (minimum order amount and/or valid coupon) and test orders both below and above the threshold.
- **Local pickup:** enable only when customers can collect from the stated shop location. State collection hours and handover process in the shop's customer information.
- **Shipping classes:** use only when bulky/heavy product charges are genuinely different. Test mixed carts containing products from each class.

If tax is applied to shipping, have the accountant confirm the correct tax status/class before enabling it. Shipping method availability does not prove that the tax treatment is correct.

## 4. Protect areas the shop does not serve

Open the final **Locations not covered by your other zones** zone.

- If the shop does not deliver to unmatched destinations, leave this zone with **no enabled delivery method**. Checkout should then tell customers that no shipping option is available.
- Do not add a nationwide flat rate simply to make every address pass checkout unless nationwide service and its actual price have been confirmed.
- If the shop offers a real fallback service, document its coverage and rate and test it separately.

## 5. Test checkout with a destination matrix

Use a disposable/staging site, synthetic customer data and products. For each row, enter a complete address at checkout and record the shipping method, quoted amount and final order total.

| Test destination | Expected result |
| --- | --- |
| Shop's own delivery area | Only the intended local zone and its agreed rate appear |
| A second served city/area | The matching zone and that area's agreed rate appear |
| A nearby area outside service | No shipping option, unless an explicitly approved fallback exists |
| A remote area | No shipping option or the explicitly agreed remote-area charge |
| Missing/incomplete address | Checkout requests the missing address details; no guessed rate |
| Cart below free-shipping threshold | Normal paid method appears |
| Cart at/above free-shipping threshold | Free method appears only if all configured conditions are met |
| Mixed shipping classes | Total matches the configured class calculation and agreed quote |

Also test a guest checkout and a signed-in customer checkout. Confirm the selected shipping method and amount are retained on the WooCommerce order, the order total matches checkout, and customer/admin emails show the expected information.

## 6. Verify in Gshoping

1. Open **Gshoping → Store readiness**.
2. Review **Shipping zones and methods**. The diagnostic lists each zone, its location rules and enabled/disabled methods.
3. Treat the result as a configuration inventory, not approval: it intentionally remains a warning when a method exists because real destination coverage and charges still require owner testing. No enabled method is a critical setup issue.
4. Place a staging order to each supported destination and verify order fulfilment and tracking updates separately. Manual shipment tracking is available; live courier API integrations are not included.

## 7. Before production

The owner must sign off the destination matrix and rates, confirm courier service/fees and return handling, verify tax on shipping with the accountant, and complete a real delivery trial. Keep screenshots or written records of the agreed rates and tested destinations. Do not mark shipping as launch-ready merely because a zone or method appears in the settings page.
