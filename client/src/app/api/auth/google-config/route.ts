import { NextResponse } from 'next/server';

export const dynamic = 'force-dynamic';

export async function GET() {
  const clientId =
    process.env.NEXT_PUBLIC_GOOGLE_CLIENT_ID?.trim() ||
    process.env.GOOGLE_CLIENT_ID?.trim() ||
    '';

  return NextResponse.json(
    { clientId },
    {
      headers: {
        'Cache-Control': 'no-store',
      },
    }
  );
}
