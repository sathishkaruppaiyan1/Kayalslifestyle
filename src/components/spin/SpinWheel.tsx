import { useRef, useState } from "react";
import { useLocation } from "react-router-dom";
import { toast } from "sonner";
import { CircleNotch, Copy, Gift } from "@phosphor-icons/react";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import OtpLogin from "@/components/auth/OtpLogin";
import { useAuth } from "@/contexts/AuthContext";
import { useSpinConfig, useSpinWheel, type Slice, type SpinResult } from "@/hooks/useSpinWheel";
import { formatDay } from "@/lib/utils";

const SIZE = 200;
const C = SIZE / 2;
const R = 94;
const SPIN_MS = 5000;

const point = (angle: number, radius: number) => {
  const rad = (angle * Math.PI) / 180;
  return [C + radius * Math.sin(rad), C - radius * Math.cos(rad)];
};

// Pick black or white text for a slice colour.
const textOn = (hex: string) => {
  const n = parseInt(hex.replace("#", "").padEnd(6, "0").slice(0, 6), 16);
  const luma = 0.299 * ((n >> 16) & 255) + 0.587 * ((n >> 8) & 255) + 0.114 * (n & 255);
  return luma > 150 ? "#1f1f1f" : "#ffffff";
};

const shorten = (label: string) => (label.length > 17 ? `${label.slice(0, 16)}…` : label);

const Wheel = ({ slices, rotation }: { slices: Slice[]; rotation: number }) => {
  const step = 360 / slices.length;
  return (
    <div className="relative mx-auto w-full max-w-[300px]">
      {/* Pointer */}
      <div
        className="absolute left-1/2 top-[-6px] z-10 h-0 w-0 -translate-x-1/2"
        style={{ borderLeft: "10px solid transparent", borderRight: "10px solid transparent", borderTop: "20px solid #1f1f1f" }}
      />
      <svg
        viewBox={`0 0 ${SIZE} ${SIZE}`}
        className="w-full rounded-full shadow-lg"
        style={{ transform: `rotate(${rotation}deg)`, transition: `transform ${SPIN_MS}ms cubic-bezier(0.12, 0.6, 0.1, 1)` }}
        role="img"
        aria-label="Spin wheel"
      >
        <circle cx={C} cy={C} r={R + 4} fill="#1f1f1f" />
        {slices.map((slice, i) => {
          const [x1, y1] = point(i * step, R);
          const [x2, y2] = point((i + 1) * step, R);
          const mid = (i + 0.5) * step;
          return (
            <g key={i}>
              <path
                d={`M ${C} ${C} L ${x1} ${y1} A ${R} ${R} 0 ${step > 180 ? 1 : 0} 1 ${x2} ${y2} Z`}
                fill={slice.color}
                stroke="#ffffff"
                strokeWidth="1"
              />
              <text
                transform={`rotate(${mid - 90} ${C} ${C})`}
                x={C + R - 8}
                y={C + 3}
                textAnchor="end"
                fontSize={slices.length > 6 ? 8 : 9}
                fontWeight="700"
                fill={textOn(slice.color)}
              >
                {shorten(slice.label)}
              </text>
            </g>
          );
        })}
        <circle cx={C} cy={C} r="12" fill="#ffffff" stroke="#1f1f1f" strokeWidth="3" />
      </svg>
    </div>
  );
};

const copy = (text: string) =>
  navigator.clipboard.writeText(text).then(
    () => toast.success("Copied"),
    () => toast.error("Could not copy"),
  );

const SpinWheel = () => {
  const { pathname } = useLocation();
  const { isAuthenticated } = useAuth();
  const { data: config } = useSpinConfig();
  const { status, spin, refreshStatus } = useSpinWheel();
  const [open, setOpen] = useState(false);
  const [rotation, setRotation] = useState(0);
  const [spinning, setSpinning] = useState(false);
  const [result, setResult] = useState<SpinResult | null>(null);
  const timer = useRef<ReturnType<typeof setTimeout>>();

  // Keep the button out of the way where the shopper is paying.
  if (!config?.enabled || config.slices.length < 2 || /^\/(checkout|thank-you)/.test(pathname)) return null;

  const slices = config.slices;
  const step = 360 / slices.length;

  const onSpin = async () => {
    try {
      const won = await spin.mutateAsync();
      setSpinning(true);
      // Land the chosen slice under the pointer after a few full turns.
      setRotation((r) => Math.ceil(r / 360) * 360 + 360 * 6 + (360 - (won.index + 0.5) * step));
      timer.current = setTimeout(() => {
        setSpinning(false);
        setResult(won);
        refreshStatus();
      }, SPIN_MS + 300);
    } catch (e) {
      toast.error((e as Error).message);
      refreshStatus();
    }
  };

  const s = status.data;

  return (
    <>
      <button
        type="button"
        onClick={() => setOpen(true)}
        aria-label={config.title}
        className="fixed bottom-20 left-4 z-[60] flex items-center gap-2 rounded-full bg-foreground px-4 py-3 text-sm font-bold text-background shadow-lg transition-transform duration-300 hover:scale-105 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-foreground focus-visible:ring-offset-2 lg:bottom-5 lg:left-5"
      >
        <Gift className="h-5 w-5" />
        {config.title}
      </button>

      <Dialog
        open={open}
        onOpenChange={(next) => {
          // Closing mid-spin would hide a prize that is already won.
          if (!next && spinning) return;
          setOpen(next);
        }}
      >
        <DialogContent className="max-h-[92vh] max-w-md overflow-y-auto">
          <DialogHeader>
            <DialogTitle className="text-center text-2xl">{config.title}</DialogTitle>
            <DialogDescription className="text-center">Spin once for a special offer on your next order.</DialogDescription>
          </DialogHeader>

          <Wheel slices={slices} rotation={rotation} />

          <div className="space-y-3 text-center">
            {result ? (
              result.won ? (
                <>
                  <p className="text-lg font-bold">You won {result.prize}!</p>
                  <button
                    type="button"
                    onClick={() => copy(result.code.toUpperCase())}
                    className="inline-flex items-center gap-2 border border-dashed px-3 py-1 font-bold uppercase"
                  >
                    {result.code} <Copy className="h-4 w-4" />
                  </button>
                  <p className="text-sm text-muted-foreground">
                    It is saved to your account{result.expires ? ` and valid until ${formatDay(result.expires)}` : ""}. You will see it at checkout.
                  </p>
                </>
              ) : (
                <p className="text-lg font-bold">{result.prize}</p>
              )
            ) : !isAuthenticated ? (
              <>
                <p className="text-sm">Verify your WhatsApp number to spin.</p>
                <OtpLogin />
              </>
            ) : status.isLoading ? (
              <CircleNotch className="mx-auto h-6 w-6 animate-spin text-muted-foreground" />
            ) : status.error ? (
              <p className="text-sm text-muted-foreground">{(status.error as Error).message}</p>
            ) : s?.can_spin ? (
              <Button className="w-full" size="lg" disabled={spin.isPending || spinning} onClick={onSpin}>
                {spin.isPending || spinning ? <CircleNotch className="h-5 w-5 animate-spin" /> : "SPIN"}
              </Button>
            ) : (
              <>
                <p className="text-sm">
                  {s?.next_spin ? `You can spin again on ${formatDay(s.next_spin)}.` : "You have already used your spin."}
                </p>
                {s?.last?.code && (
                  <p className="text-sm text-muted-foreground">
                    Your last prize: {s.last.prize} ({s.last.code.toUpperCase()}). Find it in My Account → My Rewards.
                  </p>
                )}
              </>
            )}
          </div>
        </DialogContent>
      </Dialog>
    </>
  );
};

export default SpinWheel;
