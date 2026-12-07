import { Suspense } from 'react';
import type { Metadata } from 'next';
import { Header } from '@/components/layout/header';
import { Footer } from '@/components/layout/footer';
import { ResetPasswordForm } from '@/components/auth/password-reset-forms';
import { LoaderCircle } from 'lucide-react';

export const metadata: Metadata = {
  title: 'Reset Password | Sapphire Trails',
  robots: { index: false, follow: false },
};

export default function ResetPasswordPage() {
  return (
    <div className="flex min-h-screen flex-col bg-background">
      <Header />
      <main className="relative flex-1 bg-background-alt py-14 sm:py-20 flex items-center">
        <div className="w-full">
          <Suspense
            fallback={
              <div className="flex items-center justify-center py-20">
                <LoaderCircle className="h-8 w-8 animate-spin text-primary" />
              </div>
            }
          >
            <ResetPasswordForm />
          </Suspense>
        </div>
      </main>
      <Footer />
    </div>
  );
}
