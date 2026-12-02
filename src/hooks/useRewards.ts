import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { useAuth } from "@/contexts/AuthContext";

export interface Tier {
  index: number;
  name: string;
  orders: number;
  reached: boolean;
  offer: string | null;
}

export interface Rewards {
  profile: { phone: string; name: string; email: string; birthday: string | null };
  birthday: {
    enabled: boolean;
    days_before: number;
    offer: string;
    available: boolean;
    used: boolean;
    starts: string | null;
    ends: string | null;
    code: string | null;
  };
  membership: {
    completed_orders: number;
    current: Tier | null;
    next: Tier | null;
    tiers: Tier[];
    offer_available: boolean;
  };
  points: {
    enabled: boolean;
    balance: number;
    per: number;
    slabs: { index: number; points: number; value: number }[];
    history: { delta: string; reason: string; created_at: string }[];
  };
  referral: {
    enabled: boolean;
    code: string;
    friend_offer: string | null;
    reward: string | null;
    successful: number;
  };
  coupons: { code: string; offer: string; expires: string | null }[];
}

export type OfferType = "birthday" | "tier" | "referral";

const REFERRAL_KEY = "referral_code";

/** Remembers ?ref=CODE from a shared link until checkout. */
export const captureReferral = () => {
  try {
    const code = new URLSearchParams(window.location.search).get("ref");
    if (code && /^[a-z0-9]{4,20}$/i.test(code)) localStorage.setItem(REFERRAL_KEY, code.toUpperCase());
  } catch {
    /* storage unavailable */
  }
};

export const savedReferral = () => {
  try {
    return localStorage.getItem(REFERRAL_KEY) || "";
  } catch {
    return "";
  }
};

export async function callLoyalty<T>(token: string, body: Record<string, unknown>, onExpired: () => void): Promise<T> {
  const url = import.meta.env.VITE_SUPABASE_URL;
  const key = import.meta.env.VITE_SUPABASE_PUBLISHABLE_KEY;
  const res = await fetch(`${url}/functions/v1/loyalty`, {
    method: "POST",
    headers: {
      apikey: key,
      Authorization: `Bearer ${key}`,
      "Content-Type": "application/json",
      "x-customer-token": token,
    },
    body: JSON.stringify(body),
  }).catch(() => {
    throw new Error("Rewards are unavailable right now.");
  });
  const data = await res.json().catch(() => null);
  if (res.status === 401) onExpired();
  if (!res.ok || !data) throw new Error(data?.error || "Rewards are unavailable right now.");
  return data as T;
}

export const useRewards = () => {
  const { user, logout } = useAuth();
  const queryClient = useQueryClient();
  const token = user?.token ?? "";
  // "rewards" data is personal, so it is keyed by phone and never persisted for long.
  const queryKey = ["rewards", user?.phoneNumber];

  const query = useQuery({
    queryKey,
    enabled: !!token,
    staleTime: 0,
    gcTime: 0,
    retry: 1,
    queryFn: () => callLoyalty<Rewards>(token, { action: "dashboard" }, logout),
  });

  const saveProfile = useMutation({
    mutationFn: (fields: { name?: string; email?: string; birthday?: string }) =>
      callLoyalty<Rewards>(token, { action: "profile", ...fields }, logout),
    onSuccess: (data) => queryClient.setQueryData(queryKey, data),
  });

  const redeem = useMutation({
    mutationFn: (slab: number) => callLoyalty<Rewards>(token, { action: "redeem", slab }, logout),
    onSuccess: (data) => queryClient.setQueryData(queryKey, data),
  });

  const claim = useMutation({
    mutationFn: (input: { type: OfferType; referral_code?: string }) =>
      callLoyalty<{ code: string }>(token, { action: "claim", ...input }, logout),
  });

  return { ...query, saveProfile, redeem, claim };
};
