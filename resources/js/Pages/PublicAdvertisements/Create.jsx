

import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import './Create.css';

export default function Create() {
    const { flash = {} } = usePage().props;

    const [imagePreview, setImagePreview] = useState(null);
    const [logoPreview, setLogoPreview] = useState(null);

    const {
        data,
        setData,
        post,
        processing,
        errors,
        reset,
    } = useForm({
        advertiser_name: '',
        business_name: '',
        contact_name: '',
        contact_email: '',
        contact_phone: '',
        title: '',
        message: '',
        image: null,
        logo: null,
        image_alt: '',
        cta_text: '',
        destination_url: '',
    });

    useEffect(() => {
        return () => {
            if (imagePreview) URL.revokeObjectURL(imagePreview);
            if (logoPreview) URL.revokeObjectURL(logoPreview);
        };
    }, [imagePreview, logoPreview]);

    const handleFile = (field, file) => {
        if (field === 'image') {
            setImagePreview(file ? URL.createObjectURL(file) : null);
        }

        if (field === 'logo') {
            setLogoPreview(file ? URL.createObjectURL(file) : null);
        }

        setData(field, file || null);
    };

    const submit = (event) => {
        event.preventDefault();

        post('/advertise', {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                reset();
                setImagePreview(null);
                setLogoPreview(null);
            },
        });
    };

    return (
        <>
            <Head title="Omba Tangazo | NACPASI" />

            <main className="advertise-page">
                <header className="advertise-header">
                    <Link href="/" className="advertise-brand">
                        <img
                            src="/images/logo.png"
                            alt="NACPASI"
                        />
                        <span>
                            <strong>NACPASI</strong>
                            <small>CONNECT. MANAGE. GROW.</small>
                        </span>
                    </Link>

                    <a href="https://nacpasi.co.tz">
                        Tovuti Kuu
                    </a>
                </header>

                <section className="advertise-hero">
                    <span className="advertise-eyebrow">
                        NACPASI ADVERTISING
                    </span>

                    <h1>
                        Tangaza Biashara Yako
                        <span> kwa NACPASI Connect</span>
                    </h1>

                    <p>
                        Wasilisha tangazo lako lifanyiwe ukaguzi.
                        Likikubaliwa, litaweza kuonekana kwenye
                        captive portal za NACPASI Connect.
                    </p>
                </section>

                <section className="advertise-card">
                    {flash.success && (
                        <div className="advertise-success">
                            <strong>Ombi limepokelewa!</strong>
                            <p>{flash.success}</p>
                        </div>
                    )}

                    {errors.advertisement && (
                        <div className="advertise-error">
                            {errors.advertisement}
                        </div>
                    )}

                    <form onSubmit={submit}>
                        <div className="advertise-section-heading">
                            <span>01</span>
                            <div>
                                <h2>Taarifa za biashara</h2>
                                <p>
                                    Tueleze kuhusu biashara yako na
                                    namna ya kuwasiliana nawe.
                                </p>
                            </div>
                        </div>

                        <div className="advertise-grid">
                            <Field
                                label="Jina la mwombaji"
                                required
                                error={errors.advertiser_name}
                            >
                                <input
                                    value={data.advertiser_name}
                                    onChange={e => setData(
                                        'advertiser_name',
                                        e.target.value
                                    )}
                                    maxLength="150"
                                    required
                                    placeholder="Jina lako kamili"
                                />
                            </Field>

                            <Field
                                label="Jina la biashara"
                                error={errors.business_name}
                            >
                                <input
                                    value={data.business_name}
                                    onChange={e => setData(
                                        'business_name',
                                        e.target.value
                                    )}
                                    maxLength="150"
                                    placeholder="Mfano: ABC Traders"
                                />
                            </Field>

                            <Field
                                label="Mtu wa mawasiliano"
                                error={errors.contact_name}
                            >
                                <input
                                    value={data.contact_name}
                                    onChange={e => setData(
                                        'contact_name',
                                        e.target.value
                                    )}
                                    maxLength="150"
                                    placeholder="Jina la mhusika"
                                />
                            </Field>

                            <Field
                                label="Namba ya simu"
                                error={errors.contact_phone}
                            >
                                <input
                                    type="tel"
                                    value={data.contact_phone}
                                    onChange={e => setData(
                                        'contact_phone',
                                        e.target.value
                                    )}
                                    maxLength="30"
                                    placeholder="+255..."
                                />
                            </Field>

                            <Field
                                label="Barua pepe"
                                error={errors.contact_email}
                            >
                                <input
                                    type="email"
                                    value={data.contact_email}
                                    onChange={e => setData(
                                        'contact_email',
                                        e.target.value
                                    )}
                                    maxLength="150"
                                    placeholder="biashara@example.com"
                                />
                            </Field>
                        </div>

                        <div className="advertise-section-heading">
                            <span>02</span>
                            <div>
                                <h2>Maudhui ya tangazo</h2>
                                <p>
                                    Andika ujumbe mfupi unaovutia
                                    wateja wako.
                                </p>
                            </div>
                        </div>

                        <div className="advertise-grid">
                            <Field
                                label="Kichwa cha tangazo"
                                required
                                error={errors.title}
                            >
                                <input
                                    value={data.title}
                                    onChange={e => setData(
                                        'title',
                                        e.target.value
                                    )}
                                    maxLength="150"
                                    required
                                    placeholder="Mfano: Punguzo la 20%"
                                />
                            </Field>

                            <Field
                                label="Maandishi ya kitufe"
                                error={errors.cta_text}
                            >
                                <input
                                    value={data.cta_text}
                                    onChange={e => setData(
                                        'cta_text',
                                        e.target.value
                                    )}
                                    maxLength="50"
                                    placeholder="Tembelea sasa"
                                />
                            </Field>

                            <div className="advertise-full">
                                <Field
                                    label="Ujumbe wa tangazo"
                                    required
                                    error={errors.message}
                                >
                                    <textarea
                                        value={data.message}
                                        onChange={e => setData(
                                            'message',
                                            e.target.value
                                        )}
                                        maxLength="500"
                                        rows="4"
                                        required
                                        placeholder="Eleza bidhaa au huduma unayotangaza..."
                                    />
                                    <small>
                                        {data.message.length}/500
                                    </small>
                                </Field>
                            </div>

                            <div className="advertise-full">
                                <Field
                                    label="Link ya biashara (HTTPS)"
                                    error={errors.destination_url}
                                >
                                    <input
                                        type="url"
                                        value={data.destination_url}
                                        onChange={e => setData(
                                            'destination_url',
                                            e.target.value
                                        )}
                                        maxLength="2048"
                                        placeholder="https://example.com"
                                    />
                                </Field>
                            </div>
                        </div>

                        <div className="advertise-section-heading">
                            <span>03</span>
                            <div>
                                <h2>Picha za tangazo</h2>
                                <p>
                                    Picha kuu ni lazima. Logo ni hiari.
                                </p>
                            </div>
                        </div>

                        <div className="advertise-grid">
                            <Field
                                label="Picha kuu ya tangazo"
                                required
                                error={errors.image}
                            >
                                <input
                                    type="file"
                                    accept="image/jpeg,image/png,image/webp"
                                    required
                                    onChange={e => handleFile(
                                        'image',
                                        e.target.files?.[0]
                                    )}
                                />

                                {imagePreview && (
                                    <img
                                        className="advertise-preview"
                                        src={imagePreview}
                                        alt="Preview ya tangazo"
                                    />
                                )}
                            </Field>

                            <Field
                                label="Logo ya biashara (hiari)"
                                error={errors.logo}
                            >
                                <input
                                    type="file"
                                    accept="image/jpeg,image/png,image/webp"
                                    onChange={e => handleFile(
                                        'logo',
                                        e.target.files?.[0]
                                    )}
                                />

                                {logoPreview && (
                                    <img
                                        className="advertise-logo-preview"
                                        src={logoPreview}
                                        alt="Preview ya logo"
                                    />
                                )}
                            </Field>

                            <div className="advertise-full">
                                <Field
                                    label="Maelezo ya picha (alt text)"
                                    error={errors.image_alt}
                                >
                                    <input
                                        value={data.image_alt}
                                        onChange={e => setData(
                                            'image_alt',
                                            e.target.value
                                        )}
                                        maxLength="180"
                                        placeholder="Eleza picha kwa ufupi"
                                    />
                                </Field>
                            </div>
                        </div>

                        <div className="advertise-notice">
                            <strong>Hatua za uchapishaji</strong>
                            <p>
                                Kutuma ombi hakumaanishi tangazo
                                limechapishwa. Timu ya NACPASI
                                italikagua, kuliidhinisha na
                                kupanga eneo litakaloonekana.
                            </p>
                        </div>

                        <button
                            type="submit"
                            disabled={processing}
                            className="advertise-submit"
                        >
                            {processing
                                ? 'Inatuma ombi...'
                                : 'Tuma Ombi la Tangazo'}
                        </button>
                    </form>
                </section>

                <footer className="advertise-footer">
                    © {new Date().getFullYear()} NACPASI Connect.
                    Haki zote zimehifadhiwa.
                </footer>
            </main>
        </>
    );
}

function Field({ label, required, error, children }) {
    return (
        <label className="advertise-field">
            <span>
                {label}
                {required && <b> *</b>}
            </span>
            {children}
            {error && (
                <small className="advertise-field-error">
                    {error}
                </small>
            )}
        </label>
    );
}
