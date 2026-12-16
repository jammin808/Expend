import { Toaster } from '@/components/toaster';
import AuthLayoutTemplate from '@/layouts/auth/auth-simple-layout';

export default function AuthLayout({ children, title, description, ...props }: { children: React.ReactNode; title: string; description: string }) {
    return (
        <AuthLayoutTemplate title={title} description={description} {...props}>
            {children}
            {/* The server's words on these pages too (a press refused for too many tries in a minute), as on every other page. */}
            <Toaster />
        </AuthLayoutTemplate>
    );
}
