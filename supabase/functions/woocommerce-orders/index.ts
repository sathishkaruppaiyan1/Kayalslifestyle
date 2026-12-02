import { serve } from "https://deno.land/std@0.168.0/http/server.ts";

// The storefront's only way to read or write WooCommerce orders. Anyone can call
// it, so nothing from the browser is trusted:
//   GET  ?phone=…            own orders; needs a signed login token
//   GET  ?email=…&order_id=… track one order
//   POST                     create an order; prices are checked against the store
//   PUT                      cancel / fail the order just created (needs order_key)

const corsHeaders = {
  "Access-Control-Allow-Origin": "*",
  "Access-Control-Allow-Headers": "authorization, x-client-info, apikey, content-type, x-customer-token",
  "Access-Control-Allow-Methods": "GET, POST, PUT, OPTIONS",
};

const json = (body: unknown, status = 200) =>
  new Response(JSON.stringify(body), {
    status,
    headers: { ...corsHeaders, "Content-Type": "application/json", "Cache-Control": "no-store" },
  });

class Refused extends Error {
  constructor(message: string, public status = 400) {
    super(message);
  }
}

/* Session token check — keep identical in whatsapp-verify-otp and loyalty. */
const fromB64url = (s: string) =>
  Uint8Array.from(atob(s.replace(/-/g, "+").replace(/_/g, "/")), (c) => c.charCodeAt(0));

async function phoneFromToken(token: string | null): Promise<string | null> {
  const secret = Deno.env.get("SUPABASE_SERVICE_ROLE_KEY");
  const [payload, signature] = (token ?? "").split(".");
  if (!secret || !payload || !signature) return null;
  try {
    const key = await crypto.subtle.importKey(
      "raw", new TextEncoder().encode(secret), { name: "HMAC", hash: "SHA-256" }, false, ["verify"],
    );
    const ok = await crypto.subtle.verify("HMAC", key, fromB64url(signature), new TextEncoder().encode(payload));
    if (!ok) return null;
    const data = JSON.parse(new TextDecoder().decode(fromB64url(payload)));
    return data.exp > Date.now() && /^\d{10}$/.test(data.phone) ? data.phone : null;
  } catch {
    return null;
  }
}

const localPhone = (p: unknown) => String(p ?? "").replace(/\D/g, "").slice(-10);
const text = (v: unknown, max = 200) => String(v ?? "").slice(0, max);

const pick = (source: any, keys: string[]) =>
  Object.fromEntries(keys.filter((k) => source?.[k] !== undefined).map((k) => [k, text(source[k])]));

const metaFrom = (list: unknown, allowed?: string[]) =>
  (Array.isArray(list) ? list : [])
    .filter((m: any) => typeof m?.key === "string" && (!allowed || allowed.includes(m.key)))
    // Keys starting with "_" are WooCommerce internals.
    .filter((m: any) => allowed || !m.key.startsWith("_"))
    .slice(0, 20)
    .map((m: any) => ({ key: text(m.key, 60), value: text(m.value, 300) }));

const ADDRESS = ["first_name", "last_name", "address_1", "address_2", "city", "state", "postcode", "country"];
const isOnline = (method: string) => /razorpay|cashfree/i.test(method);

serve(async (req) => {
  if (req.method === "OPTIONS") return new Response(null, { headers: corsHeaders });

  try {
    const storeUrlRaw = Deno.env.get("WOOCOMMERCE_STORE_URL");
    const consumerKey = Deno.env.get("WOOCOMMERCE_CONSUMER_KEY");
    const consumerSecret = Deno.env.get("WOOCOMMERCE_CONSUMER_SECRET");
    if (!storeUrlRaw || !consumerKey || !consumerSecret) {
      throw new Error("WooCommerce credentials not configured");
    }
    const storeUrl = storeUrlRaw.replace(/\/+$/, "");

    const woo = async (path: string, method = "GET", body?: unknown) => {
      const res = await fetch(`${storeUrl}/wp-json/wc/v3/${path}`, {
        method,
        headers: {
          Authorization: "Basic " + btoa(`${consumerKey}:${consumerSecret}`),
          "Content-Type": "application/json",
        },
        body: body ? JSON.stringify(body) : undefined,
      });
      if (!res.ok) {
        const errorText = await res.text();
        console.error("WooCommerce API error:", res.status, errorText);
        throw new Error(`WooCommerce API error: ${res.status} - ${errorText}`);
      }
      return res.json();
    };

    const url = new URL(req.url);
    const tokenPhone = await phoneFromToken(req.headers.get("x-customer-token"));

    if (req.method === "GET") {
      const orderId = url.searchParams.get("order_id");
      const email = url.searchParams.get("email")?.toLowerCase().trim();

      if (orderId) {
        if (!/^\d+$/.test(orderId) || !email) throw new Refused("Order ID and billing email are required");
        const found = await woo(`orders?include=${orderId}`);
        const o = found[0];
        if (!o || o.billing?.email?.toLowerCase().trim() !== email) return json({ orders: [] });
        // Status only: no address or contact details for an unauthenticated lookup.
        const { id, status, date_created, total, currency, payment_method_title } = o;
        const line_items = o.line_items.map((li: any) => ({ quantity: li.quantity }));
        return json({ orders: [{ id, status, date_created, total, currency, payment_method_title, line_items }] });
      }

      if (!tokenPhone) throw new Refused("Please log in again to see your orders.", 401);
      // "search" matches billing fields; the exact filter below decides ownership.
      const found = await woo(`orders?per_page=100&orderby=date&order=desc&search=${tokenPhone}`);
      const recent = await woo(`orders?per_page=100&orderby=date&order=desc`);
      const all = new Map<number, any>([...found, ...recent].map((o: any) => [o.id, o]));
      const mine = [...all.values()].filter((o) => {
        const verified = o.meta_data?.find((m: any) => m.key === "kayals_customer_phone")?.value;
        return localPhone(verified || o.billing?.phone) === tokenPhone;
      });
      mine.sort((a, b) => String(b.date_created).localeCompare(String(a.date_created)));
      return json({ orders: mine });
    }

    if (req.method === "POST") {
      const body = await req.json();
      const items = Array.isArray(body?.line_items) ? body.line_items : [];
      if (!items.length || items.length > 100) throw new Refused("The order has no items.");

      // Each line must be charged at a price the store actually lists.
      const cache = new Map<string, Promise<any>>();
      const get = (path: string) => cache.get(path) ?? cache.set(path, woo(path)).get(path)!;
      const line_items = await Promise.all(
        items.map(async (item: any) => {
          const productId = Number(item.product_id);
          const variationId = Number(item.variation_id) || undefined;
          const quantity = Number(item.quantity);
          if (!productId || !Number.isInteger(quantity) || quantity < 1) throw new Refused("Invalid order item.");
          const product = await get(`products/${productId}`);
          const variation = variationId ? await get(`products/${productId}/variations/${variationId}`) : null;
          // A variation with its own price must be charged that price; one without inherits the product's.
          const unitPrice = Number(variation?.price) > 0 ? Number(variation.price) : Number(product.price);
          const total = Number(item.total);
          if (!(unitPrice > 0) || Math.abs(unitPrice * quantity - total) > 1) {
            throw new Refused(`The price of ${product.name} has changed. Please remove it from your cart and add it again.`);
          }
          return {
            product_id: productId,
            variation_id: variationId,
            quantity,
            subtotal: String(total),
            total: String(total),
            meta_data: metaFrom(item.meta_data),
          };
        }),
      );

      const method = text(body.payment_method, 60) || "cod";
      const coupons = Array.isArray(body.coupon_lines) ? body.coupon_lines : [];
      if (coupons.length > 1) throw new Refused("Only one coupon can be used per order.");

      const meta_data = metaFrom(body.meta_data, ["whatsapp_number", "alternate_phone", "kayals_birthday"]);
      // Set only from the verified token; reward coupons check it.
      if (tokenPhone) meta_data.push({ key: "kayals_customer_phone", value: tokenPhone });

      const order = await woo("orders", "POST", {
        payment_method: method,
        payment_method_title: text(body.payment_method_title),
        set_paid: false,
        status: isOnline(method) ? "pending" : "processing",
        billing: pick(body.billing, [...ADDRESS, "email", "phone"]),
        shipping: pick(body.shipping, ADDRESS),
        line_items,
        ...(coupons.length ? { coupon_lines: [{ code: text(coupons[0]?.code, 60) }] } : {}),
        meta_data,
      });
      console.log("Order created. ID:", order.id);
      return json(order);
    }

    if (req.method === "PUT") {
      const body = await req.json();
      const id = String(url.searchParams.get("id") || body.id || "");
      if (!/^\d+$/.test(id)) throw new Refused("Order ID is required");
      if (!["cancelled", "failed"].includes(body.status)) throw new Refused("This change is not allowed.", 403);

      const order = await woo(`orders/${id}`);
      const age = Date.now() - new Date(order.date_created_gmt + "Z").getTime();
      const unpaid = ["pending", "failed"].includes(order.status) ||
        (order.status === "processing" && !isOnline(order.payment_method) && !order.date_paid);
      if (!body.order_key || body.order_key !== order.order_key || !unpaid || age > 60 * 60 * 1000) {
        throw new Refused("This order can no longer be changed.", 403);
      }
      const updated = await woo(`orders/${id}`, "PUT", {
        status: body.status,
        meta_data: metaFrom(body.meta_data, ["_razorpay_failure_reason", "_razorpay_failure_code"]),
      });
      return json({ id: updated.id, status: updated.status });
    }

    return json({ error: "Method not allowed" }, 405);
  } catch (error) {
    if (error instanceof Refused) return json({ error: error.message }, error.status);
    const message = error instanceof Error ? error.message : "Unknown error";
    console.error("Error in woocommerce-orders function:", message);
    return json({ error: message }, 500);
  }
});
