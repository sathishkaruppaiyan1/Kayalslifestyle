import { createContext, useContext, useState, useEffect, ReactNode } from "react";

interface User {
  phoneNumber: string;
  name: string;
  email?: string;
  /** Signed by whatsapp-verify-otp; proves this phone number to the server. */
  token: string;
}

interface AuthContextType {
  user: User | null;
  isLoading: boolean;
  /** Omit the token to update the profile of the current session. */
  login: (phoneNumber: string, name?: string, email?: string, token?: string) => void;
  logout: () => void;
  isAuthenticated: boolean;
}

const AuthContext = createContext<AuthContextType | undefined>(undefined);

const SESSION_KEY = 'auth_session';

export const getSessionToken = (): string | null => {
  try {
    return JSON.parse(localStorage.getItem(SESSION_KEY) || 'null')?.token ?? null;
  } catch {
    return null;
  }
};

export const AuthProvider = ({ children }: { children: ReactNode }) => {
  const [user, setUser] = useState<User | null>(null);
  const [isLoading, setIsLoading] = useState(true);

  useEffect(() => {
    // Restore session from localStorage - persist forever (no expiry)
    try {
      const sessionData = localStorage.getItem(SESSION_KEY);
      if (sessionData) {
        try {
          const session = JSON.parse(sessionData);
          // Sessions saved before signed tokens existed must log in once more.
          if (!session.token) {
            localStorage.removeItem(SESSION_KEY);
            return;
          }
          setUser({
            phoneNumber: session.phoneNumber,
            name: session.name || `User ${session.phoneNumber}`,
            email: session.email,
            token: session.token,
          });
        } catch (e) {
          console.warn("Failed to parse session data:", e);
          localStorage.removeItem(SESSION_KEY);
        }
      }
    } catch (e) {
      console.warn("Failed to access localStorage:", e);
    } finally {
      setIsLoading(false);
    }
  }, []);

  const login = (phoneNumber: string, name?: string, email?: string, token?: string) => {
    const sessionToken = token || getSessionToken();
    if (!sessionToken) return;
    const userData: User = {
      phoneNumber,
      name: name || `User ${phoneNumber}`,
      email,
      token: sessionToken,
    };
    setUser(userData);
    localStorage.setItem(SESSION_KEY, JSON.stringify(userData));
  };

  const logout = () => {
    setUser(null);
    localStorage.removeItem(SESSION_KEY);
  };

  return (
    <AuthContext.Provider
      value={{
        user,
        isLoading,
        login,
        logout,
        isAuthenticated: !!user,
      }}
    >
      {children}
    </AuthContext.Provider>
  );
};

export const useAuth = () => {
  const context = useContext(AuthContext);
  if (context === undefined) {
    throw new Error("useAuth must be used within an AuthProvider");
  }
  return context;
};
