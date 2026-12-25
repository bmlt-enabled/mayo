import { useState, useEffect, useCallback, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { apiFetch } from '../../util';

// Field names must match BmltEnabled\Mayo\Rest\Helpers\SubmissionGuard.
export const TOKEN_FIELD = 'mayo_form_token';
export const HONEYPOT_FIELD = 'mayo_website';

/**
 * Anti-bot support for the public submission forms (#364).
 *
 * Fetches a signed, single-use form token when the form loads (the REST
 * response isn't page-cached, so this works on cached pages) and exposes a
 * honeypot field that people never see. Call appendTo(formData), or add
 * `fields` to a JSON body, before submitting and refresh() after every submit attempt, since each token can
 * be used only once.
 */
export const useSubmissionGuard = () => {
    const [token, setToken] = useState('');
    const [honeypot, setHoneypot] = useState('');
    const mounted = useRef(true);

    const refresh = useCallback(async () => {
        try {
            const result = await apiFetch('/form-token', { cache: 'no-store' });
            if (mounted.current && result?.token) {
                setToken(result.token);
            }
        } catch (error) {
            // The server rejects the submission with a clear message if the
            // token is missing, so there's nothing more to do here.
        }
    }, []);

    useEffect(() => {
        mounted.current = true;
        refresh();
        return () => {
            mounted.current = false;
        };
    }, [refresh]);

    // For forms that send JSON.
    const fields = { [TOKEN_FIELD]: token, [HONEYPOT_FIELD]: honeypot };

    const appendTo = useCallback((data) => {
        data.append(TOKEN_FIELD, token);
        data.append(HONEYPOT_FIELD, honeypot);
        return data;
    }, [token, honeypot]);

    const honeypotField = (
        <div
            className="mayo-form-hp"
            aria-hidden="true"
            style={{ position: 'absolute', left: '-10000px', top: 'auto', width: '1px', height: '1px', overflow: 'hidden' }}
        >
            {/* No id: two forms on one page would otherwise share it. */}
            <label>
                {__('Leave this field empty', 'mayo-events-manager')}
                <input
                    type="text"
                    name={HONEYPOT_FIELD}
                    value={honeypot}
                    onChange={(e) => setHoneypot(e.target.value)}
                    tabIndex={-1}
                    autoComplete="off"
                />
            </label>
        </div>
    );

    return { token, fields, appendTo, refresh, honeypotField };
};
