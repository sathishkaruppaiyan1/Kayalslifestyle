# Rewards: go-live steps

Do all of these in one sitting. Between step 3 and step 5 the old website cannot show "My Orders".

## 1. WordPress (app.kayalslifestyle.com)
Use **one** of these:
- **Code Snippets:** add a new PHP snippet, paste everything in `wordpress/kayals-rewards/kayals-rewards.php` *except the first `<?php` line*, set "Run everywhere", activate.
- **Plugin:** put that file in a folder `kayals-rewards`, zip it, upload under Plugins → Add New, activate.

Then open **WooCommerce → Kayals Rewards**, enter your offers, tick the "On" boxes, save, and copy the **API key**. Everything is off until you do this.

## 2. Supabase secret
Project `rzeopubfxaytrrnbthhm` → Edge Functions → Secrets → add `KAYALS_REWARDS_KEY` with the copied key.

## 3. Supabase functions
Deploy, with "Verify JWT" **off**:
`loyalty` (new), `whatsapp-verify-otp`, `whatsapp-send-otp`, `woocommerce-orders`.

## 4. Database
SQL Editor → run `supabase/migrations/20261130000000_lock_auth_tables.sql`.
Run it after step 3. The functions must be using the service role key (the default), otherwise login stops working.

## 5. Website
`npm run build`, then upload the contents of `dist/` to Hostinger `public_html`.
Zip with a tool that writes forward-slash paths (not Windows PowerShell `Compress-Archive`).

## 6. Test
1. Log in with WhatsApp OTP (everyone has to log in once again).
2. My Account shows the six tabs with real numbers.
3. At checkout, save a birthday within 15 days, apply the offer, place a test order.
4. Mark it **Completed** in WooCommerce: points appear, the order count goes up.
5. Open the referral link in a private window, order with a second number, complete it: the referrer is rewarded.
6. Pay one order with each payment method, and cancel one payment midway.

## How the rules behave
- One reward coupon per order.
- Points are earned on order total minus shipping, from the day points are switched on. Cancelled or refunded orders take them back. Partial refunds do not.
- Membership counts all completed orders for the phone number, including old ones.
- The customer saves a birthday once; change it under Kayals Rewards → Edit a customer.

## Spin wheel (optional add-on)
1. WordPress: add a **second** snippet from `wordpress/kayals-rewards/kayals-spin-wheel.php` (without the first `<?php` line). It needs the Kayals Rewards snippet to stay active.
2. WooCommerce → Kayals Spin Wheel: edit the slices, tick **On**, save.
3. Supabase: redeploy `loyalty` (it gained three actions).
4. Website: upload the new build.

The button appears on every page except checkout. Prizes are single-use coupons tied to the winner's phone number; they show up in My Account → My Rewards and in checkout's offer list.
