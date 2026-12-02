import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { useAuth } from "@/contexts/AuthContext";
import { callLoyalty } from "@/hooks/useRewards";

export interface Slice {
  label: string;
  color: string;
  win: boolean;
}

export interface SpinConfig {
  enabled: boolean;
  title: string;
  slices: Slice[];
}

export interface SpinStatus {
  enabled: boolean;
  can_spin: boolean;
  next_spin: string | null;
  last: { prize: string; code: string } | null;
}

export interface SpinResult {
  index: number;
  prize: string;
  won: boolean;
  code: string;
  expires: string | null;
}

/** The wheel's slices. Public, so it also works before login. */
export const useSpinConfig = () =>
  useQuery({
    queryKey: ["spin-config"],
    staleTime: 10 * 60 * 1000,
    retry: false,
    queryFn: () => callLoyalty<SpinConfig>("", { action: "spin_config" }, () => undefined),
  });

export const useSpinWheel = () => {
  const { user, logout } = useAuth();
  const queryClient = useQueryClient();
  const token = user?.token ?? "";
  const statusKey = ["spin-status", user?.phoneNumber];

  const status = useQuery({
    queryKey: statusKey,
    enabled: !!token,
    staleTime: 0,
    gcTime: 0,
    retry: false,
    queryFn: () => callLoyalty<SpinStatus>(token, { action: "spin_status" }, logout),
  });

  const spin = useMutation({
    mutationFn: () => callLoyalty<SpinResult>(token, { action: "spin" }, logout),
    onSuccess: () => {
      // A prize coupon now exists, so refresh anything that lists coupons.
      queryClient.invalidateQueries({ queryKey: ["rewards"] });
    },
  });

  return { status, spin, refreshStatus: () => queryClient.invalidateQueries({ queryKey: statusKey }) };
};
