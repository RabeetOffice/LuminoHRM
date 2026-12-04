import { Link } from '@inertiajs/react';
import { cn } from '@/lib/utils';
import { index as usersIndex } from '@/routes/users';
import { index as rolesIndex } from '@/routes/users/roles';

/** The two pages of Users & Roles: the accounts, and what each role may do. Links (each is its own page). */
export function UsersNav({ current }: { current: 'users' | 'roles' }) {
    const items = [
        { key: 'users', label: 'Users', href: usersIndex() },
        { key: 'roles', label: 'Roles & permissions', href: rolesIndex() },
    ] as const;

    return (
        <nav aria-label="Users & Roles" className="border-b">
            <ul className="-mb-px flex gap-4">
                {items.map((item) => (
                    <li key={item.key}>
                        <Link
                            href={item.href}
                            aria-current={
                                current === item.key ? 'page' : undefined
                            }
                            className={cn(
                                'inline-flex border-b-2 px-1 pb-2 text-sm font-medium transition-colors',
                                current === item.key
                                    ? 'border-primary text-foreground'
                                    : 'border-transparent text-muted-foreground hover:text-foreground',
                            )}
                        >
                            {item.label}
                        </Link>
                    </li>
                ))}
            </ul>
        </nav>
    );
}
