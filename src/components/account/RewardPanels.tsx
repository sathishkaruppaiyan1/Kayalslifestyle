import { useState, type ReactNode } from "react";
import { toast } from "sonner";
import { CircleNotch, Copy, WhatsappLogo } from "@phosphor-icons/react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Progress } from "@/components/ui/progress";
import { useRewards, type Rewards } from "@/hooks/useRewards";
import { formatDay } from "@/lib/utils";

const copy = (text: string) =>
  navigator.clipboard.writeText(text).then(
    () => toast.success("Copied"),
    () => toast.error("Could not copy"),
  );

const Panel = ({ title, description, children }: { title: string; description: string; children: (data: Rewards) => ReactNode }) => {
  const { data, error, isLoading } = useRewards();
  return (
    <Card>
      <CardHeader>
        <CardTitle>{title}</CardTitle>
        <CardDescription>{description}</CardDescription>
      </CardHeader>
      <CardContent className="space-y-4">
        {isLoading ? (
          <div className="flex justify-center py-10">
            <CircleNotch className="h-6 w-6 animate-spin text-muted-foreground" />
          </div>
        ) : !data ? (
          <p className="text-muted-foreground">{(error as Error | null)?.message || "Not available right now."}</p>
        ) : (
          children(data)
        )}
      </CardContent>
    </Card>
  );
};

const CouponCode = ({ code }: { code: string }) => (
  <button type="button" onClick={() => copy(code.toUpperCase())} className="inline-flex items-center gap-2 border border-dashed px-3 py-1 font-bold uppercase">
    {code} <Copy className="h-4 w-4" />
  </button>
);

export const MembershipPanel = () => (
  <Panel title="My Membership" description="Your tier grows with every completed order">
    {({ membership: m }) => (
      <>
        <div>
          <p className="text-2xl font-heading">{m.current ? `${m.current.name} Member` : "Not a member yet"}</p>
          <p className="text-sm text-muted-foreground">
            {m.completed_orders} completed order{m.completed_orders === 1 ? "" : "s"}
            {m.next ? ` · ${m.next.orders - m.completed_orders} more to reach ${m.next.name}` : ""}
          </p>
          {m.next && <Progress className="mt-3" value={(m.completed_orders / m.next.orders) * 100} />}
          {m.current?.offer && (
            <p className="mt-3 text-sm font-medium">
              {m.offer_available ? `Your offer: ${m.current.offer}. Apply it at checkout.` : `You have used your ${m.current.name} offer.`}
            </p>
          )}
        </div>
        <div className="divide-y border">
          {m.tiers.map((t) => (
            <div key={t.index} className={`flex justify-between gap-3 p-3 text-sm ${t.reached ? "bg-muted font-medium" : ""}`}>
              <span>{t.name}</span>
              <span className="text-muted-foreground">
                {t.orders} orders{t.offer ? ` · ${t.offer}` : ""}
              </span>
            </div>
          ))}
        </div>
      </>
    )}
  </Panel>
);

export const RewardsPanel = () => {
  const { redeem } = useRewards();
  const onRedeem = async (slab: number) => {
    try {
      await redeem.mutateAsync(slab);
      toast.success("Coupon created. Use it at checkout.");
    } catch (e) {
      toast.error((e as Error).message);
    }
  };

  return (
    <Panel title="My Rewards" description="Earn points on completed orders and turn them into coupons">
      {({ points, coupons }) => (
        <>
          <div>
            <p className="text-3xl font-heading">{points.balance} points</p>
            {points.enabled && points.per > 0 && (
              <p className="text-sm text-muted-foreground">1 point for every Rs. {points.per} spent</p>
            )}
          </div>
          {points.enabled && points.slabs.length > 0 && (
            <div className="grid gap-2 sm:grid-cols-3">
              {points.slabs.map((s) => (
                <Button
                  key={s.index}
                  variant="outline"
                  className="h-auto flex-col py-3"
                  disabled={redeem.isPending || points.balance < s.points}
                  onClick={() => onRedeem(s.index)}
                >
                  <span className="font-bold">Rs. {s.value} coupon</span>
                  <span className="text-xs text-muted-foreground">Redeem {s.points} points</span>
                </Button>
              ))}
            </div>
          )}
          {coupons.length > 0 && (
            <div className="space-y-2">
              <p className="font-medium">My coupons</p>
              {coupons.map((c) => (
                <div key={c.code} className="flex flex-wrap items-center justify-between gap-2 border p-3 text-sm">
                  <CouponCode code={c.code} />
                  <span>
                    {c.offer}
                    {c.expires ? ` · expires ${formatDay(c.expires)}` : ""}
                  </span>
                </div>
              ))}
            </div>
          )}
          {points.history.length > 0 && (
            <div>
              <p className="font-medium mb-2">History</p>
              <div className="divide-y border text-sm">
                {points.history.map((h, i) => (
                  <div key={i} className="flex justify-between gap-3 p-3">
                    <span>
                      {h.reason} <span className="text-muted-foreground">· {formatDay(h.created_at)}</span>
                    </span>
                    {Number(h.delta) !== 0 && (
                      <span className="font-bold">{Number(h.delta) > 0 ? `+${h.delta}` : h.delta}</span>
                    )}
                  </div>
                ))}
              </div>
            </div>
          )}
        </>
      )}
    </Panel>
  );
};

export const ReferralPanel = () => (
  <Panel title="My Referral Code" description="Share it with friends">
    {({ referral: r }) => {
      const link = `${window.location.origin}/?ref=${r.code}`;
      const message = `Shop at Kayals Lifestyle with my code ${r.code}${r.friend_offer ? ` and get ${r.friend_offer} on your first order` : ""}: ${link}`;
      return !r.enabled ? (
        <p className="text-muted-foreground">Referrals are not active right now.</p>
      ) : (
        <>
          <CouponCode code={r.code} />
          <ul className="list-disc pl-5 text-sm space-y-1">
            {r.friend_offer && <li>Your friend gets {r.friend_offer} on their first order.</li>}
            {r.reward && <li>You get {r.reward} when that order is completed.</li>}
            <li>Successful referrals: {r.successful}</li>
          </ul>
          <div className="flex flex-wrap gap-2">
            <Button asChild>
              <a href={`https://wa.me/?text=${encodeURIComponent(message)}`} target="_blank" rel="noreferrer">
                <WhatsappLogo className="mr-2 h-4 w-4" /> Share on WhatsApp
              </a>
            </Button>
            <Button variant="outline" onClick={() => copy(link)}>
              <Copy className="mr-2 h-4 w-4" /> Copy link
            </Button>
          </div>
        </>
      );
    }}
  </Panel>
);

export const BirthdayPanel = () => {
  const { saveProfile, claim } = useRewards();
  const [date, setDate] = useState("");
  const [code, setCode] = useState("");

  const attempt = async (action: () => Promise<unknown>) => {
    try {
      await action();
    } catch (e) {
      toast.error((e as Error).message);
    }
  };

  return (
    <Panel title="My Birthday Coupon" description="A special offer around your birthday">
      {({ birthday: b, profile }) =>
        !profile.birthday ? (
          <div className="space-y-2">
            <Label htmlFor="dashboard-birthday">Add your birthday (it cannot be changed later)</Label>
            <div className="flex gap-2">
              <Input id="dashboard-birthday" type="date" max={new Date().toISOString().slice(0, 10)} value={date} onChange={(e) => setDate(e.target.value)} />
              <Button disabled={!date || saveProfile.isPending} onClick={() => attempt(() => saveProfile.mutateAsync({ birthday: date }))}>
                Save
              </Button>
            </div>
          </div>
        ) : !b.enabled ? (
          <p className="text-muted-foreground">The birthday offer is not active right now.</p>
        ) : b.used ? (
          <p>You have used this year's birthday offer. See you next birthday.</p>
        ) : !b.available ? (
          <p>
            Your {b.offer} offer opens on <strong>{formatDay(b.starts)}</strong> and ends on <strong>{formatDay(b.ends)}</strong>.
          </p>
        ) : (
          <>
            <p>
              <strong>{b.offer}</strong>, valid until {formatDay(b.ends)}.
            </p>
            {b.code || code ? (
              <CouponCode code={b.code || code} />
            ) : (
              <Button disabled={claim.isPending} onClick={() => attempt(async () => setCode((await claim.mutateAsync({ type: "birthday" })).code))}>
                Get my coupon
              </Button>
            )}
          </>
        )
      }
    </Panel>
  );
};
