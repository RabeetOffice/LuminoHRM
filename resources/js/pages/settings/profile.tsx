import { Form, Head, usePage } from '@inertiajs/react';
import { useState } from 'react';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useCan } from '@/hooks/use-can';
import { edit } from '@/routes/profile';

export default function Profile() {
    const { auth } = usePage().props;
    const canChangeEmail = useCan()('users.manage');
    const [email, setEmail] = useState(auth.user.email);
    const emailChanged =
        canChangeEmail &&
        email.trim().toLowerCase() !== auth.user.email.toLowerCase();

    return (
        <>
            <Head title="Profile settings" />

            <h1 className="sr-only">Profile settings</h1>

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title="Profile"
                    description={
                        canChangeEmail
                            ? 'Update your name and sign-in email'
                            : 'Update your name'
                    }
                />

                <Form
                    {...ProfileController.update.form()}
                    options={{
                        preserveScroll: true,
                    }}
                    className="space-y-6"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="name">Name</Label>

                                <Input
                                    id="name"
                                    className="mt-1 block w-full"
                                    defaultValue={auth.user.name}
                                    name="name"
                                    required
                                    autoComplete="name"
                                    placeholder="Full name"
                                />

                                <InputError
                                    className="mt-2"
                                    message={errors.name}
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="email">Email address</Label>

                                <Input
                                    id="email"
                                    type="email"
                                    className="mt-1 block w-full"
                                    name={canChangeEmail ? 'email' : undefined}
                                    value={
                                        canChangeEmail ? email : auth.user.email
                                    }
                                    onChange={(event) =>
                                        setEmail(event.target.value)
                                    }
                                    required={canChangeEmail}
                                    readOnly={!canChangeEmail}
                                    disabled={!canChangeEmail}
                                    autoComplete="username"
                                />

                                <p className="text-sm text-muted-foreground">
                                    {canChangeEmail
                                        ? 'You sign in with this email, and password reset links go to it.'
                                        : 'Contact an Admin to change your email.'}
                                </p>

                                <InputError message={errors.email} />
                            </div>

                            {emailChanged && (
                                <div className="grid gap-2">
                                    <Label htmlFor="current_password">
                                        Current password
                                    </Label>

                                    <PasswordInput
                                        id="current_password"
                                        name="current_password"
                                        required
                                        autoComplete="current-password"
                                        placeholder="Needed to change your email"
                                    />

                                    <InputError
                                        message={errors.current_password}
                                    />
                                </div>
                            )}

                            <div className="flex items-center gap-4">
                                <Button
                                    disabled={processing}
                                    data-test="update-profile-button"
                                >
                                    Save
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            </div>
        </>
    );
}

Profile.layout = {
    breadcrumbs: [
        {
            title: 'Profile settings',
            href: edit(),
        },
    ],
};
