import React, { useEffect, useState } from 'react';
import QRCode from 'qrcode';
import type { QrSessionCreateResponse } from '../../lib/publicApi';

interface QrHandoffModalProps {
    session: QrSessionCreateResponse;
    onClose: () => void;
}

export const QrHandoffModal: React.FC<QrHandoffModalProps> = ({ session, onClose }) => {
    const [dataUrl, setDataUrl] = useState<string | null>(null);
    const [copied, setCopied] = useState(false);

    useEffect(() => {
        let active = true;
        void QRCode.toDataURL(session.share_url, {
            width: 280,
            margin: 2,
            errorCorrectionLevel: 'M',
        }).then((url) => {
            if (active) {
                setDataUrl(url);
            }
        });

        return () => {
            active = false;
        };
    }, [session.share_url]);

    const expiresText = new Date(session.expires_at).toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit',
    });

    const handleCopy = async () => {
        try {
            await navigator.clipboard.writeText(session.share_url);
            setCopied(true);
            setTimeout(() => setCopied(false), 2000);
        } catch {
            setCopied(false);
        }
    };

    return (
        <div
            className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/70 p-4"
            role="dialog"
            aria-modal="true"
            aria-labelledby="qr-modal-title"
        >
            <div className="w-full max-w-md space-y-4 rounded-2xl border border-slate-200 bg-white p-6 text-center shadow-2xl">
                <div className="flex items-start justify-between gap-2 text-left">
                    <div>
                        <h2 id="qr-modal-title" className="text-lg font-bold text-slate-900">
                            Scan to Continue on Phone
                        </h2>
                        <p className="text-xs text-slate-600">
                            Generated locally in your browser · Valid for {session.expires_in_hours} hours (until{' '}
                            {expiresText}).
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-lg border border-slate-300 px-3 py-1 text-sm font-semibold text-slate-700 hover:bg-slate-100"
                    >
                        Close
                    </button>
                </div>

                {session.is_preview && (
                    <div className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-900">
                        Admin Draft Preview QR — pinned to Draft MapVersion #{session.map_version_id}.
                    </div>
                )}

                <div className="flex justify-center">
                    {dataUrl ? (
                        <img
                            src={dataUrl}
                            alt="QR code for mobile campus navigation"
                            className="h-64 w-64 rounded-xl border border-slate-200 bg-white p-2 shadow-sm"
                        />
                    ) : (
                        <div className="flex h-64 w-64 items-center justify-center rounded-xl border border-slate-200 bg-slate-50 text-xs text-slate-500">
                            Rendering local QR code...
                        </div>
                    )}
                </div>

                <div className="rounded-lg bg-slate-100 px-3 py-2 font-mono text-[11px] break-all text-slate-700">
                    {session.share_url}
                </div>

                <div className="grid grid-cols-2 gap-2">
                    <button
                        type="button"
                        onClick={handleCopy}
                        className="min-h-12 rounded-xl border-2 border-slate-300 bg-white py-2 text-sm font-bold text-slate-800 hover:bg-slate-50"
                    >
                        {copied ? 'Link Copied ✓' : 'Copy Link'}
                    </button>
                    <a
                        href={session.share_url}
                        target="_blank"
                        rel="noreferrer"
                        className="flex min-h-12 items-center justify-center rounded-xl bg-sky-600 py-2 text-sm font-bold text-white hover:bg-sky-700"
                    >
                        Open Mobile View ↗
                    </a>
                </div>

                <p className="text-[11px] text-slate-500">
                    Privacy notice: FindMonarchs stores only an anonymous route snapshot for up to 8 hours. No phone
                    number, login, or GPS location is collected.
                </p>
            </div>
        </div>
    );
};
