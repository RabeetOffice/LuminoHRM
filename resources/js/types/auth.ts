export type User = {
    id: number;
    name: string;
    email: string;
    email_verified_at: string | null;
    /** The person's own employee photo (an authorised URL), or null: initials are shown. */
    avatar?: string | null;
};

export type Role = 'admin' | 'hr' | 'manager' | 'employee';

export type Auth = {
    user: User;
    /** One of the four role names, or '' when the user has no role. */
    role: string;
    /** Permission names the user holds, e.g. 'org.manage'. */
    permissions: string[];
};

export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    created_at_diff: string;
    last_used_at_diff: string | null;
};

export type TwoFactorSetupData = {
    svg: string;
    url: string;
};

export type TwoFactorSecretKey = {
    secretKey: string;
};
