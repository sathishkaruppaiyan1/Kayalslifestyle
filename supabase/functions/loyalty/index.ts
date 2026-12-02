import { serve } from "https://deno.land/std@0.168.0/http/server.ts";
import { createClient } from "https://esm.sh/@supabase/supabase-js@2";

// Gateway between the storefront and the "Kayals Rewards" WordPress plugin.
// The shopper's phone number comes only from their signed login token, never
// from the request body.
//
// POST (header x-customer-token) { action: "dashboard" }
//                                { action: "profile", name?, email?, birthday? }
//                                { action: "claim", type: "birthday"|"tier"|"referral", referral_code? }
//                                { action: "redeem", slab }
//                                { action: "spin_status" } | { action: "spin" }
// POST (no login needed)         { action: "spin_config" }   the wheel's slices
//
// Secrets: WOOCOMMERCE_STORE_URL, KAYALS_REWARDS_KEY (shown in WooCommerce → Kayals Rewards)

const corsHeaders = {
  "Access-Control-Allow-Origin": "*",
  "Access-Control-Allow-Headers": "authorization, x-client-info, apikey, content-type, x-customer-token",
  "Access-Control-Allow-Methods": "POST, OPTIONS",
};

const json = (body: unknown, status = 200) =>
  new Response(JSON.stringify(body), {
    status,
    headers: { ...corsHeaders, "Content-Type": "application/json", "Cache-Control": "no-store" },
  });

/* Session token check — keep identical in whatsapp-verify-otp and woocommerce-orders. */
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

// Actions anyone may call; everything else needs a verified login.
const PUBLIC_ACTIONS = ["spin_config"];

serve(async (req) => {
  if (req.method === "OPTIONS") return new Response(null, { headers: corsHeaders });
  if (req.method !== "POST") return json({ error: "Method not allowed" }, 405);

  try {
    const body = await req.json();
    const action = String(body?.action ?? "");
    const fields: Record<string, string[]> = {
      dashboard: [],
      profile: ["name", "email", "birthday"],
      claim: ["type", "referral_code"],
      redeem: ["slab"],
      spin_config: [],
      spin_status: [],
      spin: [],
    };
    if (!Object.hasOwn(fields, action)) return json({ error: "Unknown action" }, 400);

    const phone = await phoneFromToken(req.headers.get("x-customer-token"));
    if (!phone && !PUBLIC_ACTIONS.includes(action)) return json({ error: "Please log in again." }, 401);

    const storeUrl = Deno.env.get("WOOCOMMERCE_STORE_URL")?.replace(/\/+$/, "");
    const apiKey = Deno.env.get("KAYALS_REWARDS_KEY");
    if (!storeUrl || !apiKey) return json({ error: "Rewards are not set up yet." }, 503);

    const payload: Record<string, unknown> = phone ? { phone } : {};
    for (const f of fields[action]) if (body[f] !== undefined) payload[f] = body[f];

    // spin_config -> /spin-config
    const res = await fetch(`${storeUrl}/wp-json/kayals-rewards/v1/${action.replace("_", "-")}`, {
      method: "POST",
      headers: { "Content-Type": "application/json", "X-Kayals-Key": apiKey },
      body: JSON.stringify(payload),
    });
    const data = await res.json().catch(() => null);
    if (!res.ok || !data) {
      console.error("Rewards API error", res.status, data);
      return json({ error: data?.error || "Rewards are unavailable right now." }, res.status === 400 ? 400 : 502);
    }

    // Keep the login profile in step so the name and email survive the next login.
    if (action === "profile" && (body.name !== undefined || body.email !== undefined)) {
      const supabase = createClient(Deno.env.get("SUPABASE_URL")!, Deno.env.get("SUPABASE_SERVICE_ROLE_KEY")!);
      const { error } = await supabase
        .from("users")
        .update({
          ...(body.name !== undefined ? { name: body.name || null } : {}),
          ...(body.email !== undefined ? { email: body.email || null } : {}),
          updated_at: new Date().toISOString(),
        })
        .eq("phone_number", phone);
      if (error) console.error("Could not update users row:", error);
    }

    return json(data);
  } catch (error) {
    console.error("Error in loyalty:", error);
    return json({ error: "Rewards are unavailable right now." }, 500);
  }
});
