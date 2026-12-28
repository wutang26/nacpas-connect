
import { Head, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import './Index.css';

const formatMoney = (amount, locale = 'en-TZ') =>
    new Intl.NumberFormat(locale, {
        maximumFractionDigits: 0,
    }).format(Number(amount || 0));

const getNumberLocale = (country) => {
    const locales = {
        Tanzania: 'en-TZ',
        Kenya: 'en-KE',
        Uganda: 'en-UG',
        Rwanda: 'en-RW',
        Burundi: 'fr-BI',
        'United States': 'en-US',
    };

    return locales[country] || 'en-TZ';
};

const formatDuration = (minutes) => {
    const duration = Number(minutes || 0);

    if (duration < 60) {
        return `Dakika ${duration}`;
    }

    if (duration % 1440 === 0) {
        return `Siku ${duration / 1440}`;
    }

    if (duration % 60 === 0) {
        return `Masaa ${duration / 60}`;
    }

    return `Dakika ${Math.floor(duration / 60)} saa ${duration % 60}`;
};


const normalizePhone = (value) => {
    return value.replace(/[\s\-()]/g, '');
};

const isValidTanzanianPhone = (value) => {
    const phone = normalizePhone(value);

    return /^(0[67]\d{8}|\+255[67]\d{8}|255[67]\d{8})$/.test(phone);
};

const isValidVoucherCode = (value) => {
    const raw = value
        .toUpperCase()
        .replace(/[\s-]/g, '')
        .replace(/^NCP/, '');

    return /^(?:[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]{8}|[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]{16})$/.test(raw);
};


// function AdvertisementCarousel({ advertisements = [] }) {
//     const [activeIndex, setActiveIndex] = useState(0);

//     useEffect(() => {
//         if (advertisements.length <= 1) return;

//         const timer = setInterval(() => {
//             setActiveIndex((current) =>
//                 (current + 1) % advertisements.length
//             );
//         }, 6000);

//         return () => clearInterval(timer);
//     }, [advertisements.length]);

//     if (!advertisements.length) return null;

//     const activeAd = advertisements[activeIndex];

//     if (!activeAd) return null;

//     const imagePath = activeAd.image_path
//         ? `/storage/${activeAd.image_path}`
//         : null;

//     const logoPath = activeAd.logo_path
//         ? `/storage/${activeAd.logo_path}`
//         : null;

//     const destinationUrl =
//         typeof activeAd.destination_url === 'string' &&
//         /^https:\/\//i.test(activeAd.destination_url)
//             ? activeAd.destination_url
//             : null;

//     const previousAd = () => {
//         setActiveIndex((current) =>
//             (current - 1 + advertisements.length) % advertisements.length
//         );
//     };

//     const nextAd = () => {
//         setActiveIndex((current) =>
//             (current + 1) % advertisements.length
//         );
//     };

//     return (
//         <section
//             className="portal-advertisements"
//             aria-label="Matangazo ya biashara"
//         >
//             <div className="portal-ad-header">
//                 <span className="portal-ad-label">
//                     <span className="portal-ad-live-dot"></span>
//                     MATANGAZO
//                 </span>

//                 <div className="portal-ad-header-actions">
//                     <a
//                         href="/advertise"
//                         className="portal-advertise-here"
//                         aria-label="Advertise Here - Wasilisha tangazo lako"
//                     >
//                         <span aria-hidden="true">📢</span>
//                         Advertise Here
//                     </a>

//                     <span className="portal-ad-counter">
//                         {activeIndex + 1} / {advertisements.length}
//                     </span>
//                 </div>
//             </div>

//             <article className="portal-ad-card" key={activeAd.id}>
//                 {imagePath && (
//                     <div className="portal-ad-image">
//                         <img
//                             src={imagePath}
//                             alt={activeAd.image_alt || activeAd.title || 'Tangazo'}
//
//                          loading="lazy" decoding="async" fetchPriority="low" />
//                     </div>
//                 )}

//                 <div className="portal-ad-content">
//                     {logoPath && (
//                         <img
//                             className="portal-ad-logo"
//                             src={logoPath}
//                             alt=""
//
//                          loading="lazy" decoding="async" fetchPriority="low" />
//                     )}

//                     <div className="portal-ad-copy">
//                         <h2>{activeAd.title}</h2>
//                         <p>{activeAd.message}</p>

//                         {destinationUrl && activeAd.cta_text && (
//                             <a
//                                 className="portal-ad-cta"
//                                 href={destinationUrl}
//                                 target="_blank"
//                                 rel="noopener noreferrer"
//                             >
//                                 {activeAd.cta_text}
//                                 <span aria-hidden="true"> →</span>
//                             </a>
//                         )}
//                     </div>
//                 </div>
//             </article>

//             {advertisements.length > 1 && (
//                 <div className="portal-ad-controls">
//                     <button
//                         type="button"
//                         onClick={previousAd}
//                         aria-label="Tangazo lililopita"
//                     >
//                         ‹
//                     </button>

//                     <div className="portal-ad-dots">
//                         {advertisements.map((ad, index) => (
//                             <button
//                                 key={ad.id}
//                                 type="button"
//                                 className={index === activeIndex ? 'active' : ''}
//                                 onClick={() => setActiveIndex(index)}
//                                 aria-label={`Onyesha tangazo ${index + 1}`}
//                                 aria-pressed={index === activeIndex}
//                             />
//                         ))}
//                     </div>

//                     <button
//                         type="button"
//                         onClick={nextAd}
//                         aria-label="Tangazo linalofuata"
//                     >
//                         ›
//                     </button>
//                 </div>
//             )}
//         </section>
//     );
// }

function AdvertisementCarousel({ advertisements = [] }) {
    const [activeIndex, setActiveIndex] = useState(0);

    const productImages = Array.isArray(advertisements[activeIndex]?.images_url)
        ? advertisements[activeIndex].images_url.filter(Boolean)
        : [];

    const fallbackImage = advertisements[activeIndex]?.image_url;
    const imagesToShow = productImages.length
        ? productImages
        : (fallbackImage ? [fallbackImage] : []);

    // Hakikisha slide iliyochaguliwa ipo kwenye matangazo yaliyopo.
    useEffect(() => {
        setActiveIndex((current) =>
            advertisements.length > 0
                ? Math.min(current, advertisements.length - 1)
                : 0
        );
    }, [advertisements.length]);

    // Automatic sliding kila sekunde 5.
    useEffect(() => {
        if (advertisements.length <= 1) return undefined;

        const timer = window.setInterval(() => {
            setActiveIndex((current) =>
                (current + 1) % advertisements.length
            );
        }, 10000);

        return () => window.clearInterval(timer);
    }, [advertisements.length]);

    if (!Array.isArray(advertisements) || advertisements.length === 0) {
        return null;
    }

    const activeAd = advertisements[activeIndex];

    if (!activeAd) return null;

    const logoPath = activeAd.logo_url || null;

    const destinationUrl =
        typeof activeAd.destination_url === 'string' &&
        /^https:\/\//i.test(activeAd.destination_url.trim())
            ? activeAd.destination_url.trim()
            : null;

    return (
    <section
        className="portal-advertisements"
        aria-label="Matangazo ya NACPASI Connect"
    >
        {/* HEADER YA MATANGAZO */}
        <div className="portal-ad-header">
            <span className="portal-ad-label">
                <span className="portal-ad-live-dot"></span>
                MATANGAZO
            </span>

            <a
                href="/advertise"
                className="portal-advertise-here"
                aria-label="Advertise Here - Wasilisha tangazo lako"
            >
                <span aria-hidden="true">📢</span>
                Advertise Here
                <span aria-hidden="true">→</span>
            </a>
        </div>

            <div className="portal-ad-card">

                {/* Mwanamke anabaki kushoto kwenye slides zote */}
                <div className="portal-ad-person" aria-hidden="true">
                    <img
                        src="/images/nacpasi-headphones-woman.webp"
                        alt=""
                        loading="lazy"
                        decoding="async"
                        fetchPriority="low"
                    />

                    <span className="portal-ad-wifi-badge">
                        <svg viewBox="0 0 24 24" fill="none">
                            <path d="M2 8.5C7.5 3.8 16.5 3.8 22 8.5"
                                stroke="currentColor" strokeWidth="2"
                                strokeLinecap="round" />
                            <path d="M5.5 12C9.2 8.9 14.8 8.9 18.5 12"
                                stroke="currentColor" strokeWidth="2"
                                strokeLinecap="round" />
                            <path d="M9 15.5C10.8 14 13.2 14 15 15.5"
                                stroke="currentColor" strokeWidth="2"
                                strokeLinecap="round" />
                            <circle cx="12" cy="19" r="1.5" fill="currentColor" />
                        </svg>
                    </span>
                </div>

                {/* Maudhui ya matangazo yanabadilika */}
                <div
                    className="portal-ad-content"
                    key={activeAd.id || activeIndex}
                    aria-live="polite"
                >
                    <div className="portal-ad-copy">

                        <span className="portal-ad-kicker">
                            <span className="portal-ad-live-dot"></span>
                            NACPASI CONNECT · MATANGAZO
                        </span>

                        {imagesToShow.length > 0 ? (
                            <div className="portal-ad-product-slider">
                                {imagesToShow.map((image, index) => (
                                    <img
                                        key={`${image}-${index}`}
                                        src={image}
                                        alt={`${activeAd.title || 'Bidhaa'} ${index + 1}`}
                                        className="portal-ad-product-image"
                                        loading="lazy"
                                        decoding="async"
                                    />
                                ))}
                            </div>
                        ) : logoPath ? (
                            <img
                                className="portal-ad-logo"
                                src={logoPath}
                                alt="Logo ya tangazo"
                             loading="lazy" decoding="async" fetchPriority="low" />
                        ) : null}

                        <h2>
                            {activeAd.title || 'Tangazo la NACPASI Connect'}
                        </h2>

                        {activeAd.message && (
                            <p>{activeAd.message}</p>
                        )}

                        <div className="portal-ad-actions">
                            {destinationUrl && activeAd.cta_text && (
                                <a
                                    className="portal-ad-cta"
                                    href={destinationUrl}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    {activeAd.cta_text}
                                    <span aria-hidden="true"> →</span>
                                </a>
                            )}

                            <a
                                className="portal-ad-support"
                                href="tel:+255746856656"
                                aria-label="Piga simu NACPASI Support"
                            >
                                <span aria-hidden="true">☎</span>
                                0746 856 656
                            </a>
                        </div>

                    </div>
                </div>

            </div>

            {/* DOT NAVIGATION - Hakuna mishale */}
            {advertisements.length > 1 && (
                <div
                    className="portal-ad-dots"
                    aria-label="Chagua tangazo"
                >
                    {advertisements.map((ad, index) => (
                        <button
                            key={ad.id || index}
                            type="button"
                            className={
                                index === activeIndex ? 'active' : ''
                            }
                            onClick={() => setActiveIndex(index)}
                            aria-label={`Onyesha tangazo ${index + 1}`}
                            aria-pressed={index === activeIndex}
                        />
                    ))}
                </div>
            )}

        </section>
    );
}
export default function Index({
    site,
    packages = [],
    advertisements = [],
    contextToken = null,
    contextProvider = null,
}) {
    const {
        platformSettings = {},
        flash = {},
    } = usePage().props;

    const platformName = platformSettings.platform_name || 'NACPASI';

    const platformTagline =
        platformSettings.platform_tagline || 'SMART WIFI ACCESS';

    const platformCurrency = String(
        platformSettings.currency || 'TZS'
    ).toUpperCase();

    const numberLocale = getNumberLocale(platformSettings.country);

    const [selectedPackage, setSelectedPackage] = useState(null);

    const [portalNotifications, setPortalNotifications] = useState([]);

    const [identityStatus, setIdentityStatus] = useState(
        contextProvider === 'mikrotik' ? 'pending' : 'not_required'
    );

    const [identityMessage, setIdentityMessage] = useState('');

    const identityReady =
        contextProvider !== 'mikrotik' ||
        identityStatus === 'verified';

    // Navigation: packages or voucher.
    const [activeSection, setActiveSection] = useState(
        flash?.success ? 'voucher' : 'packages'
    );

    // Mobile money checkout form.
    const {
        data,
        setData,
        post,
        processing,
        errors,
    } = useForm({
        package_id: '',
        phone: '',
        context_token: contextToken || '',
    });

    // Independent voucher redemption form.
    const {
        data: voucherData,
        setData: setVoucherData,
        post: postVoucher,
        processing: voucherProcessing,
        errors: voucherErrors,
    } = useForm({
        voucher_code: '',
        phone: '',
        context_token: contextToken || '',
    });

    // Read voucher code embedded in QR URL fragment.
    useEffect(() => {
        const fragment = window.location.hash;

        if (!fragment) {
            return;
        }

        const params = new URLSearchParams(fragment.slice(1));
        const voucherCode = params.get('voucher');

        if (!voucherCode) {
            return;
        }

        setVoucherData(
            'voucher_code',
            voucherCode.toUpperCase()
        );

        setActiveSection('voucher');

        // Preserve Omada query parameters.
        window.history.replaceState(
            window.history.state,
            '',
            `${window.location.pathname}${window.location.search}`
        );
    }, [setVoucherData]);

    // Keep the voucher tab visible after successful redemption.
    useEffect(() => {
        if (flash?.success) {
            setActiveSection('voucher');
        }
    }, [flash?.success]);


    // Verify MikroTik client identity before enabling portal actions.
    // Omada does not use this endpoint and keeps its existing flow.
    useEffect(() => {
        if (contextProvider !== 'mikrotik' || !contextToken) {
            setIdentityStatus('not_required');
            setIdentityMessage('');

            return undefined;
        }

        let cancelled = false;
        let finished = false;
        let inFlight = false;

        setIdentityStatus('pending');
        setIdentityMessage('');

        const checkIdentity = async () => {
            if (cancelled || finished || inFlight) {
                return;
            }

            inFlight = true;

            try {
                const response = await fetch(
                    `/portal/${site.slug}/context/${contextToken}/status`,
                    {
                        method: 'GET',
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    }
                );

                if (cancelled) return;

                if (response.status === 404 || response.status === 410) {
                    finished = true;
                    setIdentityStatus('failed');
                    setIdentityMessage(
                        'Utambulisho wa kifaa haupatikani. Tafadhali reconnect WiFi.'
                    );

                    return;
                }

                if (!response.ok) {
                    return;
                }

                const result = await response.json();

                if (cancelled) return;

                if (result.identity_status === 'verified' && result.verified) {
                    finished = true;
                    setIdentityStatus('verified');
                    setIdentityMessage('');
                } else if (
                    result.identity_status === 'failed' ||
                    result.identity_status === 'expired'
                ) {
                    finished = true;
                    setIdentityStatus(result.identity_status);
                    setIdentityMessage(
                        result.identity_status === 'expired'
                            ? 'Muda wa uthibitishaji umeisha. Tafadhali reconnect WiFi.'
                            : (
                                result.message ||
                                'Router imeshindwa kuthibitisha kifaa. Tafadhali reconnect WiFi.'
                            )
                    );
                } else {
                    setIdentityStatus('pending');
                }
            } catch {
                // A temporary network error must not be treated as success.
                // Continue polling until verified, failed or expired.
            } finally {
                inFlight = false;
            }
        };

        checkIdentity();

        const interval = window.setInterval(checkIdentity, 2500);

        return () => {
            cancelled = true;
            window.clearInterval(interval);
        };
    }, [contextProvider, contextToken, site.slug]);

    // Poll subscription expiry notifications while the portal is open.
    useEffect(() => {
        let cancelled = false;

        const loadPortalNotifications = async () => {
            try {
                const response = await fetch(
                    `/portal/${site.slug}/notifications`,
                    {
                        method: 'GET',
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    }
                );

                if (!response.ok) return;

                const result = await response.json();

                if (!cancelled) {
                    setPortalNotifications(
                        Array.isArray(result.notifications)
                            ? result.notifications
                            : []
                    );
                }
            } catch {
                // Keep the portal usable if notification polling fails.
            }
        };

        loadPortalNotifications();

        const interval = window.setInterval(
            loadPortalNotifications,
            60000
        );

        return () => {
            cancelled = true;
            window.clearInterval(interval);
        };
    }, [site.slug]);

    const phone = data.phone;

    const selected = packages.find(
        (item) => Number(item.id) === Number(selectedPackage)
    );

    const validPhone = isValidTanzanianPhone(phone);

    const voucherPhoneValid = isValidTanzanianPhone(
        voucherData.phone
    );

    const voucherCodeValid = isValidVoucherCode(
        voucherData.voucher_code
    );

    const handlePackageSelection = (packageId) => {
        setSelectedPackage(packageId);
        setData('package_id', packageId);
    };

    const handlePhoneChange = (event) => {
        setData('phone', event.target.value);
    };

    const handleCheckout = (event) => {
        event.preventDefault();

        if (
            !selected ||
            !validPhone ||
            processing ||
            !identityReady
        ) {
            return;
        }

        post(`/portal/${site.slug}/checkout`, {
            preserveScroll: true,
        });
    };

    const handleVoucherCodeChange = (event) => {
        setVoucherData(
            'voucher_code',
            event.target.value.toUpperCase()
        );
    };

    const handleVoucherPhoneChange = (event) => {
        setVoucherData('phone', event.target.value);
    };

    const handleVoucherRedemption = (event) => {
        event.preventDefault();

        if (
            !voucherCodeValid ||
            !voucherPhoneValid ||
            voucherProcessing ||
            !identityReady
        ) {
            return;
        }

        postVoucher(`/portal/${site.slug}/redeem-voucher`, {
            preserveScroll: true,

            onSuccess: () => {
                setActiveSection('voucher');
                setVoucherData('voucher_code', '');
                setVoucherData('phone', '');
            },
        });
    };


    const handleDismissPortalNotification = async (notification) => {
        try {
            const csrfToken = document
                .querySelector('meta[name="csrf-token"]')
                ?.getAttribute('content');

            const response = await fetch(
                `/portal/${site.slug}/notifications/dismiss`,
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                    },
                    body: JSON.stringify({
                        subscription_reference: notification.subscription_reference,
                        type: notification.type,
                    }),
                }
            );

            if (!response.ok) return;

            setPortalNotifications((current) =>
                current.filter((item) =>
                    !(
                        item.subscription_reference === notification.subscription_reference
                        && item.type === notification.type
                    )
                )
            );
        } catch {
            // Do not hide the notification if the server did not confirm dismissal.
        }
    };

    return (
        <>
            <Head title={`${platformName} - WiFi Access - ${site.name}`} />

            <div className="customer-portal">

                {/* HEADER */}
                {/* <header className="portal-header">
                    <a href="/" className="portal-logo">
                    <img
                        src="/images/logo.webp"
                        alt={`${platformName} Logo`}
                        className="portal-logo-image"
                     loading="eager" decoding="async" fetchPriority="high" />

                    <div className="portal-logo-text">
                        <strong>{platformName}</strong>
                        <span>{platformTagline}</span>
                    </div>
                </a>

                    <div className="portal-security">
                        <span className="security-dot"></span>
                        Secure Portal
                    </div>
                </header> */}

                <header className="portal-header">
    <div className="portal-brand-group">
        <a href="/" className="portal-logo">
            <img
                src="/images/logo.webp"
                alt={`${platformName} Logo`}
                className="portal-logo-image"
                loading="eager"
                decoding="async"
                fetchPriority="high"
            />

            <div className="portal-logo-text">
                <strong>{platformName}</strong>
                <span>{platformTagline}</span>
            </div>
        </a>

        <div className="portal-security">
            <span className="security-dot"></span>
            Secure Portal
        </div>
    </div>
</header>

                {portalNotifications.length > 0 && (
                    <section
                        className="portal-notifications"
                        aria-label="Taarifa za kifurushi"
                    >
                        {portalNotifications.map((notification) => {
                            const expired = notification.type === 'expired';

                            return (
                                <div
                                    key={`${notification.subscription_reference}-${notification.type}`}
                                    className={`portal-notification ${expired ? 'is-expired' : 'is-reminder'}`}
                                    role={expired ? 'alert' : 'status'}
                                    aria-live={expired ? 'assertive' : 'polite'}
                                >
                                    <div className="portal-notification-icon" aria-hidden="true">
                                        {expired ? '!' : '⏰'}
                                    </div>

                                    <div className="portal-notification-content">
                                        <strong>
                                            {expired
                                                ? 'Kifurushi kimeisha'
                                                : 'Kifurushi kinakaribia kuisha'}
                                        </strong>

                                        <p>
                                            {notification.package_name
                                                ? `${notification.package_name}: `
                                                : ''}
                                            {expired
                                                ? 'Muda wa kifurushi chako umeisha. Unaweza kununua kifurushi kingine kuendelea kutumia WiFi.'
                                                : 'Kifurushi chako kitaisha ndani ya dakika 30 au chini. Jiandae kuongeza muda wa matumizi.'}
                                        </p>
                                    </div>

                                    <button
                                        type="button"
                                        className="portal-notification-dismiss"
                                        aria-label="Funga taarifa hii"
                                        title="Funga taarifa"
                                        onClick={() => handleDismissPortalNotification(notification)}
                                    >
                                        ×
                                    </button>
                                </div>
                            );
                        })}
                    </section>
                )}

                <main className="portal-container">

                    {contextProvider === 'mikrotik' && (
                        <section
                            className={`portal-identity-status is-${identityStatus}`}
                            role={
                                identityStatus === 'failed' ||
                                identityStatus === 'expired'
                                    ? 'alert'
                                    : 'status'
                            }
                            aria-live="polite"
                        >
                            <span className="portal-identity-status-icon">
                                {identityStatus === 'verified'
                                    ? '✓'
                                    : identityStatus === 'failed' ||
                                      identityStatus === 'expired'
                                        ? '!'
                                        : '…'}
                            </span>

                            <div>
                                <strong>
                                    {identityStatus === 'verified'
                                        ? 'Kifaa kimethibitishwa'
                                        : identityStatus === 'failed'
                                            ? 'Uthibitishaji umeshindikana'
                                            : identityStatus === 'expired'
                                                ? 'Uthibitishaji umeisha muda'
                                                : 'Tunathibitisha kifaa chako...'}
                                </strong>

                                <p>
                                    {identityStatus === 'verified'
                                        ? 'Sasa unaweza kununua kifurushi au kutumia voucher.'
                                        : identityMessage ||
                                          (
                                              identityStatus === 'pending'
                                                  ? 'Tafadhali subiri kwa muda mfupi kabla ya kuendelea.'
                                                  : 'Tafadhali reconnect WiFi ili ujaribu tena.'
                                          )}
                                </p>
                            </div>
                        </section>
                    )}

                    {/* HERO */}
                    <section className="portal-hero">

                        <div
                            className="wifi-icon"
                            aria-label="WiFi inapatikana"
                        >
                            <svg viewBox="0 0 64 64" aria-hidden="true">
                                <path
                                    className="wifi-wave wifi-wave-one"
                                    d="M8 24C21 12 43 12 56 24"
                                />

                                <path
                                    className="wifi-wave wifi-wave-two"
                                    d="M16 33C25 25 39 25 48 33"
                                />

                                <path
                                    className="wifi-wave wifi-wave-three"
                                    d="M24 42C29 38 35 38 40 42"
                                />

                                <circle
                                    className="wifi-dot"
                                    cx="32"
                                    cy="51"
                                    r="3"
                                />
                            </svg>
                        </div>

                        <span className="portal-eyebrow">
                            KARIBU KWENYE WIFI
                        </span>

                        {/* <h1>
                            Internet yako,
                            <span> kwa urahisi zaidi.</span>
                        </h1> */}

                        <p>
                            Chagua kifurushi unachokipenda au tumia
                            voucher yako kujiunga na huduma yetu ya internet.
                        </p>

                        {/* <div className="site-location">
                            <span>⌖</span>
                            <strong>{site.name}</strong>

                            {site.region && (
                                <span>· {site.region}</span>
                            )}
                        </div> */}
                    </section>

                    {/* DATABASE-DRIVEN ADVERTISEMENTS */}
                    <AdvertisementCarousel advertisements={advertisements} />

                    {/* SUPPORTED PAYMENT NETWORKS */}
                    <section className="payment-networks">
                        <p className="payment-networks-title">
                            MALIPO KUPITIA MITANDAO YOTE
                        </p>

                        <div className="payment-logos">
                            <img src="/images/vodacom.png" alt="Vodacom"  loading="lazy" decoding="async" fetchPriority="low" />
                            <img src="/images/airtel.png" alt="Airtel Money"  loading="lazy" decoding="async" fetchPriority="low" />
                            <img src="/images/yas.png" alt="Mixx by Yas"  loading="lazy" decoding="async" fetchPriority="low" />
                            <img src="/images/halotel.png" alt="HaloPesa"  loading="lazy" decoding="async" fetchPriority="low" />
                            <img src="/images/ttcl.png" alt="TTCL"  loading="lazy" decoding="async" fetchPriority="low" />
                        </div>
                    </section>

                    {/* MAIN NAVIGATION */}
                    <nav
                        className="portal-navigation"
                        aria-label="Aina ya huduma"
                    >
                        <button
                            type="button"
                            className={`portal-nav-button ${
                                activeSection === 'packages' ? 'active' : ''
                            }`}
                            onClick={() => setActiveSection('packages')}
                            aria-pressed={activeSection === 'packages'}
                        >
                            <span className="portal-nav-icon">
                                ◈
                            </span>

                            <span className="portal-nav-text">
                                <strong>VIFURUSHI</strong>
                                <small>Nunua Internet</small>
                            </span>
                        </button>

                        <button
                            type="button"
                            className={`portal-nav-button ${
                                activeSection === 'voucher' ? 'active' : ''
                            }`}
                            onClick={() => setActiveSection('voucher')}
                            aria-pressed={activeSection === 'voucher'}
                        >
                            <span className="portal-nav-icon">
                                ✓
                            </span>

                            <span className="portal-nav-text">
                                <strong>VOCHA</strong>
                                <small>Tumia Voucher yako</small>
                            </span>
                        </button>
                    </nav>

                    {/* PACKAGES AND MOBILE MONEY */}
                    {activeSection === 'packages' && (
                        <>
                            {/* PACKAGES */}
                            <section className="portal-panel">

                                <div className="panel-heading">
                                    <div>
                                        <h2>Vifurushi vya Internet</h2>
                                        <p>Chagua kifurushi kinachokufaa</p>
                                    </div>

                                    <span className="package-count">
                                        {packages.length} Vifurushi
                                    </span>
                                </div>

                                {packages.length > 0 ? (
                                    <div className="package-grid">

                                        {packages.map((item) => {
                                            const active =
                                                Number(selectedPackage) ===
                                                Number(item.id);

                                            return (
                                                <button
                                                    type="button"
                                                    key={item.id}
                                                    onClick={() =>
                                                        handlePackageSelection(item.id)
                                                    }
                                                    className={`package-card ${
                                                        active ? 'active' : ''
                                                    }`}
                                                    aria-pressed={active}
                                                >
                                                    <div className="package-top">
                                                        <span className="package-radio">
                                                            {active && <i />}
                                                        </span>

                                                        <span className="package-name">
                                                            {item.name}
                                                        </span>
                                                    </div>

                                                    <div className="package-price">
                                                        <strong>
                                                            {formatMoney(
                                                                item.price,
                                                                numberLocale
                                                            )}
                                                        </strong>

                                                        <span>
                                                            {item.currency ||
                                                                platformCurrency}
                                                        </span>
                                                    </div>

                                                    <div className="package-duration">
                                                        ◷ {formatDuration(
                                                            item.duration_minutes
                                                        )}
                                                    </div>

                                                    <div className="package-divider" />

                                                    <div className="package-speeds">
                                                        <div
                                                            style={{
                                                                display: 'flex',
                                                                justifyContent: 'center',
                                                                alignItems: 'center',
                                                                width: '100%',
                                                            }}
                                                        >
                                                            <strong
                                                                style={{
                                                                    color: '#218653',
                                                                    fontSize: '14px',
                                                                    fontWeight: 700,
                                                                }}
                                                            >
                                                                Unlimited Data
                                                            </strong>
                                                        </div>
                                                    </div>
                                                </button>
                                            );
                                        })}

                                    </div>
                                ) : (
                                    <div className="portal-empty">
                                        <strong>
                                            Hakuna vifurushi kwa sasa
                                        </strong>
                                        <p>
                                            Tafadhali wasiliana na msimamizi.
                                        </p>
                                    </div>
                                )}

                                {errors.package_id && (
                                    <p className="phone-error">
                                        {errors.package_id}
                                    </p>
                                )}

                            </section>

                            {/* MOBILE MONEY CHECKOUT */}
                            <section className="portal-panel checkout-panel">

                                <div className="panel-heading">
                                    <div>
                                        <h2>Nunua kifurushi</h2>
                                        <p>
                                            Lipa kwa simu kupitia mobile money
                                        </p>
                                    </div>
                                </div>

                                <form onSubmit={handleCheckout}>

                                    <label htmlFor="customer-phone">
                                        Namba ya simu
                                    </label>

                                    <div className="phone-field">
                                        <span>🇹🇿 +255</span>

                                        <input
                                            id="customer-phone"
                                            type="tel"
                                            inputMode="tel"
                                            autoComplete="tel"
                                            placeholder="0712 345 678"
                                            value={phone}
                                            onChange={handlePhoneChange}
                                            disabled={processing}
                                            aria-invalid={
                                                Boolean(errors.phone) ||
                                                (phone.length > 0 && !validPhone)
                                            }
                                        />
                                    </div>

                                    {phone.length > 0 && !validPhone && (
                                        <p className="phone-error">
                                            Tafadhali ingiza namba sahihi ya
                                            Tanzania. Mfano: 0712345678.
                                        </p>
                                    )}

                                    {errors.phone && (
                                        <p className="phone-error">
                                            {errors.phone}
                                        </p>
                                    )}

                                    <div className="order-summary">

                                        <div>
                                            <span>Kifurushi</span>

                                            <strong>
                                                {selected?.name ||
                                                    'Hakuna kilichochaguliwa'}
                                            </strong>
                                        </div>

                                        <div>
                                            <span>Kiasi cha kulipa</span>

                                            <strong>
                                                {selected
                                                    ? `${selected.currency || platformCurrency} ${formatMoney(
                                                        selected.price,
                                                        numberLocale
                                                    )}`
                                                    : `${platformCurrency} 0`}
                                            </strong>
                                        </div>

                                    </div>

                                    <button
                                        type="submit"
                                        className="continue-button"
                                        disabled={
                                            !selected ||
                                            !validPhone ||
                                            processing ||
                                            !identityReady
                                        }
                                    >
                                        {processing
                                            ? 'Inatengeneza ombi...'
                                            : 'Endelea'}

                                        {!processing && <span>→</span>}
                                    </button>

                                </form>

                                <p className="payment-notice">
                                    <strong>Angalizo:</strong> Malipo yako
                                    yatachakatwa kupitia mfumo salama. Baada ya
                                    malipo kuthibitishwa na kifaa chako
                                    kuidhinishwa na mtandao, huduma ya intaneti
                                    itawashwa.
                                </p>

                            </section>
                        </>
                    )}

                    {/* VOUCHER REDEMPTION */}
                    {activeSection === 'voucher' && (
                        <section className="portal-panel voucher-panel">

                            <div className="voucher-heading">
                                <div className="voucher-heading-icon">
                                    <span>✓</span>
                                </div>

                                <div>
                                    <h2>Una Voucher?</h2>
                                    <p>
                                        Ingiza code yako ili kutumia kifurushi
                                        ulicho nacho.
                                    </p>
                                </div>
                            </div>

                            {flash?.success && (
                                <div
                                    className="voucher-alert voucher-alert-success"
                                    role="status"
                                >
                                    <span className="voucher-alert-icon">✓</span>
                                    <p>{flash.success}</p>
                                </div>
                            )}

                            <form
                                className="voucher-form"
                                onSubmit={handleVoucherRedemption}
                            >

                                <div className="voucher-field-group">
                                    <label htmlFor="voucher-code">
                                        Voucher Code
                                    </label>

                                    <input
                                        id="voucher-code"
                                        type="text"
                                        name="voucher_code"
                                        placeholder="NCP7K9X4M2A"
                                        autoComplete="off"
                                        spellCheck="false"
                                        maxLength={40}
                                        value={voucherData.voucher_code}
                                        onChange={handleVoucherCodeChange}
                                        disabled={voucherProcessing}
                                        aria-invalid={Boolean(
                                            voucherErrors.voucher_code
                                        )}
                                    />

                                    {voucherData.voucher_code.length > 0 &&
                                        !voucherCodeValid && (
                                            <p className="voucher-field-error">
                                                Ingiza voucher code sahihi ya NACPASI.
                                            </p>
                                        )}

                                    {voucherErrors.voucher_code && (
                                        <p className="voucher-field-error">
                                            {voucherErrors.voucher_code}
                                        </p>
                                    )}
                                </div>

                                <div className="voucher-field-group">
                                    <label htmlFor="voucher-phone">
                                        Namba ya simu
                                    </label>

                                    <input
                                        id="voucher-phone"
                                        type="tel"
                                        name="phone"
                                        inputMode="tel"
                                        autoComplete="tel"
                                        placeholder="0712 345 678"
                                        value={voucherData.phone}
                                        onChange={handleVoucherPhoneChange}
                                        disabled={voucherProcessing}
                                        aria-invalid={Boolean(
                                            voucherErrors.phone
                                        )}
                                    />

                                    {voucherData.phone.length > 0 &&
                                        !voucherPhoneValid && (
                                            <p className="voucher-field-error">
                                                Ingiza namba sahihi ya Tanzania.
                                                Mfano: 0712345678.
                                            </p>
                                        )}

                                    {voucherErrors.phone && (
                                        <p className="voucher-field-error">
                                            {voucherErrors.phone}
                                        </p>
                                    )}
                                </div>

                                <button
                                    type="submit"
                                    className="voucher-submit-button"
                                    disabled={
                                        !voucherCodeValid ||
                                        !voucherPhoneValid ||
                                        voucherProcessing ||
                                        !identityReady
                                    }
                                >
                                    {voucherProcessing
                                        ? 'Inathibitisha Voucher...'
                                        : 'Tumia Voucher'}

                                    {!voucherProcessing && <span>→</span>}
                                </button>

                            </form>

                            <div className="voucher-security-note">
                                <span>🔒</span>

                                <p>
                                    Voucher inathibitishwa na mfumo kabla ya
                                    kifurushi kuanzishwa. Usimpe mtu mwingine
                                    voucher code yako.
                                </p>
                            </div>

                        </section>
                    )}

                </main>

                {/* FOOTER */}
                <footer className="portal-footer">
                    <span>
                        Powered by <strong>NAC Technologies</strong>
                    </span>

                    <span>
                        © {new Date().getFullYear()} {platformName}
                    </span>
                </footer>

            </div>
        </>
    );
}
