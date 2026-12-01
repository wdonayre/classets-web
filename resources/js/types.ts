export type Role = 'owner' | 'admin' | 'member';

export interface SharedProps {
    auth: {
        user: { id: number; name: string; email: string; is_superadmin: boolean };
        role: Role | null;
        workspace: { id: number; name: string; kind: string } | null;
        workspaces: { id: number; name: string; role: Role }[];
    } | null;
    flash: { success?: string | null; error?: string | null };
    clauthEnabled: boolean;
    errors: Record<string, string>;
    [key: string]: unknown;
}
