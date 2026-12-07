import type { Metadata } from 'next';
import { Header } from '@/components/layout/header';
import { Footer } from '@/components/layout/footer';
import { ForgotPasswordForm } from '@/components/auth/password-reset-forms';

export const metadata: Metadata = {
  title: 'Forgot Password | Sapphire Trails',
  robots: { index: false, follow: false },
};

export default function ForgotPasswordPage() {
  return (
    <div className="flex min-h-screen flex-col bg-background">
      <Header />
      <main className="relative flex-1 bg-background-alt py-14 sm:py-20 flex items-center">
        <div className="w-full">
          <ForgotPasswordForm />
        </div>
      </main>
      <Footer />
    </div>
  );
}
