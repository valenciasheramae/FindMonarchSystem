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
            className="fixed inset-0 z-50 flex items-center justify-center bg-[#2E1065]/60 p-4 backdrop-blur-sm lg:p-5"
            role="dialog"
            aria-modal="true"
            aria-labelledby="qr-modal-title"
        >
            <div className="w-full max-w-md space-y-4 rounded-3xl border border-[#EDE9FE] bg-white p-5 text-center shadow-[0_20px_50px_-12px_rgba(59,7,100,0.4)] lg:space-y-6 lg:p-7">
                <div className="flex items-start justify-between gap-3 text-left">
                    <div className="min-w-0">
                        <h2 id="qr-modal-title" className="text-xl font-extrabold text-[#3B0764] lg:text-2xl">
                            Continue on Phone
                        </h2>
                        <p className="mt-1 text-sm font-medium text-[#5B21B6]/80 lg:text-lg">
                            Scan to continue on your phone
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="min-h-[44px] min-w-[44px] shrink-0 rounded-2xl border-2 border-[#EDE9FE] bg-[#F5F2FF] px-3 text-base font-extrabold text-[#3B0764] transition hover:bg-[#EDE9FE] active:scale-[0.98] lg:min-h-[56px] lg:min-w-[56px] lg:px-4 lg:text-lg"
                    >
                        ✕
                    </button>
                </div>

                {session.is_preview && (
                    <div className="rounded-2xl border border-amber-300 bg-amber-50 px-4 py-2 text-sm font-bold text-amber-900 lg:text-base">
                        Preview Mode
                    </div>
                )}

                <div className="flex justify-center">
                    {dataUrl ? (
                        <img
                            src={dataUrl}
                            alt="QR code for mobile campus navigation"
                            className="h-56 w-56 rounded-3xl border-2 border-[#EDE9FE] bg-white p-3 shadow-[0_10px_28px_-6px_rgba(91,33,182,0.18)] sm:h-72 sm:w-72"
                        />
                    ) : (
                        <div className="flex h-56 w-56 items-center justify-center rounded-3xl border-2 border-[#EDE9FE] bg-[#F5F2FF] text-base font-bold text-[#5B21B6] sm:h-72 sm:w-72 lg:text-lg">
                            Loading QR...
                        </div>
                    )}
                </div>

                <div className="grid grid-cols-2 gap-3">
                    <button
                        type="button"
                        onClick={handleCopy}
                        className="min-h-[44px] rounded-2xl border-2 border-[#EDE9FE] bg-[#F5F2FF] py-2 text-sm font-bold text-[#3B0764] transition hover:bg-[#EDE9FE] active:scale-[0.98] lg:min-h-[56px] lg:py-2.5 lg:text-lg"
                    >
                        {copied ? 'Copied ✓' : 'Copy Link'}
                    </button>
                    <a
                        href={session.share_url}
                        target="_blank"
                        rel="noreferrer"
                        className="flex min-h-[44px] items-center justify-center rounded-2xl bg-[#5B21B6] py-2 text-sm font-extrabold text-white shadow-sm transition hover:bg-[#4C1D95] active:scale-[0.98] lg:min-h-[56px] lg:py-2.5 lg:text-lg"
                    >
                        Open Link ↗
                    </a>
                </div>
            </div>
        </div>
    );
};
