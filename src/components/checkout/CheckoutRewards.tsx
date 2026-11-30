import { useEffect, useState } from "react";
import { toast } from "sonner";
import { Gift } from "@phosphor-icons/react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import OtpLogin from "@/components/auth/OtpLogin";
import { useAuth } from "@/contexts/AuthContext";
import { savedReferral, useRewards, type OfferType } from "@/hooks/useRewards";
import { formatDay } from "@/lib/utils";

interface Props {
  birthday: string;
  onBirthdayChange: (value: string) => void;
  phone: string;
  name: string;
  email: string;
  appliedCode?: string;
  disabled?: boolean;
  onApply: (code: string) => void;
}

/** Birthday field plus the offers the shopper can use. One offer per order. */
const CheckoutRewards = ({ birthday, onBirthdayChange, phone, name, email, appliedCode, disabled, onApply }: Props) => {
  const { isAuthenticated } = useAuth();
  const { data, error, saveProfile, claim } = useRewards();
  const [referral, setReferral] = useState(savedReferral);
  const saved = data?.profile.birthday ?? null;

  useEffect(() => {
    if (saved) onBirthdayChange(saved);
  }, [saved, onBirthdayChange]);

  const saveBirthday = async () => {
    try {
      await saveProfile.mutateAsync({ birthday });
      toast.success("Birthday saved");
    } catch (e) {
      toast.error((e as Error).message);
    }
  };

  const use = async (type: OfferType) => {
    try {
      const { code } = await claim.mutateAsync({ type, referral_code: type === "referral" ? referral : undefined });
      onApply(code);
    } catch (e) {
      toast.error((e as Error).message);
    }
  };

  const busy = disabled || claim.isPending;
  const offerRow = (key: string, title: string, detail: string, action: () => void) => (
    <div key={key} className="flex items-center justify-between gap-3 border border-dashed border-border p-3">
      <div className="min-w-0">
        <p className="font-bold text-sm">{title}</p>
        <p className="text-xs text-muted-foreground">{detail}</p>
      </div>
      <Button type="button" size="sm" variant="outline" disabled={busy} onClick={action}>
        Apply
      </Button>
    </div>
  );

  return (
    <div className="space-y-4 border border-border p-4">
      <h2 className="text-lg font-bold flex items-center gap-2">
        <Gift className="h-5 w-5" /> Offers & Rewards
      </h2>

      <div>
        <Label htmlFor="birthday" className="font-bold">Birthday (optional)</Label>
        <div className="flex gap-2 mt-1">
          <Input
            id="birthday"
            type="date"
            max={new Date().toISOString().slice(0, 10)}
            value={birthday}
            readOnly={!!saved}
            className={saved ? "bg-muted" : ""}
            onChange={(e) => onBirthdayChange(e.target.value)}
          />
          {isAuthenticated && data && !saved && (
            <Button type="button" variant="outline" disabled={!birthday || saveProfile.isPending} onClick={saveBirthday}>
              Save
            </Button>
          )}
        </div>
        <p className="text-xs text-muted-foreground mt-1">
          {saved ? "Saved to your account." : "Get a birthday offer. It cannot be changed after saving."}
        </p>
      </div>

      {!isAuthenticated ? (
        <div>
          <p className="text-sm mb-2">Verify your WhatsApp number to use birthday, membership and referral offers.</p>
          <OtpLogin defaultPhone={phone} name={name} email={email} />
        </div>
      ) : error ? (
        <p className="text-sm text-muted-foreground">{(error as Error).message}</p>
      ) : !data ? (
        <p className="text-sm text-muted-foreground">Loading your offers...</p>
      ) : appliedCode ? (
        <p className="text-sm text-muted-foreground">One offer per order. Remove the applied coupon to pick another.</p>
      ) : (
        <div className="space-y-2">
          {data.birthday.available &&
            offerRow("bday", `Birthday offer: ${data.birthday.offer}`, `Valid until ${formatDay(data.birthday.ends)}`, () => use("birthday"))}
          {data.membership.offer_available && data.membership.current &&
            offerRow("tier", `${data.membership.current.name} member: ${data.membership.current.offer}`, "Membership offer", () => use("tier"))}
          {data.coupons.map((c) =>
            offerRow(c.code, `Reward coupon: ${c.offer}`, c.expires ? `Expires ${formatDay(c.expires)}` : c.code.toUpperCase(), () => onApply(c.code)),
          )}
          {data.referral.enabled && data.referral.friend_offer && data.membership.completed_orders === 0 && (
            <div>
              <Label htmlFor="referral" className="text-sm font-bold">
                Referral code ({data.referral.friend_offer} on your first order)
              </Label>
              <div className="flex gap-2 mt-1">
                <Input
                  id="referral"
                  value={referral}
                  placeholder="Friend's code"
                  onChange={(e) => setReferral(e.target.value.toUpperCase())}
                  onKeyDown={(e) => {
                    if (e.key === "Enter") {
                      e.preventDefault();
                      use("referral");
                    }
                  }}
                />
                <Button type="button" variant="outline" disabled={busy || !referral} onClick={() => use("referral")}>
                  Apply
                </Button>
              </div>
            </div>
          )}
        </div>
      )}
    </div>
  );
};

export default CheckoutRewards;
