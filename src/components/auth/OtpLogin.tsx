import { useState } from "react";
import { toast } from "sonner";
import { CircleNotch } from "@phosphor-icons/react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { useAuth } from "@/contexts/AuthContext";
import { supabase } from "@/integrations/supabase/client";

/** Compact WhatsApp OTP login for use inside the checkout page. */
const OtpLogin = ({ defaultPhone = "", name, email }: { defaultPhone?: string; name?: string; email?: string }) => {
  const { login } = useAuth();
  const [phone, setPhone] = useState("");
  const [otp, setOtp] = useState("");
  const [sentTo, setSentTo] = useState("");
  const [busy, setBusy] = useState(false);
  const number = phone || defaultPhone;

  const run = async (action: () => Promise<void>) => {
    setBusy(true);
    try {
      await action();
    } catch (error) {
      console.error("OTP login failed:", error);
      toast.error(error instanceof Error ? error.message : "Something went wrong. Please try again.");
    } finally {
      setBusy(false);
    }
  };

  const send = () =>
    run(async () => {
      if (!/^\d{10}$/.test(number)) throw new Error("Please enter a valid 10-digit WhatsApp number");
      const { data, error } = await supabase.functions.invoke("whatsapp-send-otp", {
        body: { phoneNumber: number, countryCode: "+91" },
      });
      if (error || !data?.success) throw new Error(data?.error || "Failed to send OTP");
      setSentTo(number);
      toast.success("OTP sent to your WhatsApp");
    });

  const verify = () =>
    run(async () => {
      const { data, error } = await supabase.functions.invoke("whatsapp-verify-otp", {
        body: { phoneNumber: sentTo, otp, name: name || undefined, email: email || undefined },
      });
      if (error || !data?.success) throw new Error(data?.error || "Invalid OTP. Please try again.");
      login(sentTo, data.user?.name || name, data.user?.email || email, data.sessionToken);
    });

  const onEnter = (action: () => void) => (e: React.KeyboardEvent) => {
    // This sits inside the order form; Enter must not place the order.
    if (e.key === "Enter") {
      e.preventDefault();
      action();
    }
  };

  return (
    <div className="space-y-2">
      <div className="flex gap-2">
        {sentTo ? (
          <Input
            key="otp"
            aria-label="OTP"
            inputMode="numeric"
            maxLength={6}
            placeholder="6-digit OTP"
            value={otp}
            onChange={(e) => setOtp(e.target.value.replace(/\D/g, ""))}
            onKeyDown={onEnter(verify)}
          />
        ) : (
          <Input
            key="phone"
            aria-label="WhatsApp number"
            type="tel"
            maxLength={10}
            placeholder="10 digit WhatsApp number"
            value={number}
            onChange={(e) => setPhone(e.target.value.replace(/\D/g, ""))}
            onKeyDown={onEnter(send)}
          />
        )}
        <Button type="button" variant="outline" disabled={busy} onClick={sentTo ? verify : send}>
          {busy ? <CircleNotch className="h-4 w-4 animate-spin" /> : sentTo ? "Verify" : "Send OTP"}
        </Button>
      </div>
      {sentTo && (
        <button type="button" className="text-xs underline" onClick={() => { setSentTo(""); setOtp(""); }}>
          Change number or resend
        </button>
      )}
    </div>
  );
};

export default OtpLogin;
