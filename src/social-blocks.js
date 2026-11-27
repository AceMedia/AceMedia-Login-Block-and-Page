/**
 * Editor side of the Social sign-in and Connected accounts blocks. Both are drawn by PHP on
 * the front end (includes/frontend/class-social-buttons.php), so they save nothing.
 */
import { __ } from '@wordpress/i18n';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { PanelBody, SelectControl, TextControl, ToggleControl, Notice } from '@wordpress/components';
import { registerBlockType } from '@wordpress/blocks';

const state = window.aceSocialBlocks || {};

const SetupNotice = () => (
    <Notice status="warning" isDismissible={false}>
        {__('No provider is set up yet, so visitors will see nothing here.', 'acemedia-login-block')}{' '}
        {state.settingsUrl
            ? <a href={state.settingsUrl}>{__('Open Social sign-in settings', 'acemedia-login-block')}</a>
            : __('Ask an administrator to set up Social sign-in.', 'acemedia-login-block')}
    </Notice>
);

const GOOGLE_TEXT = {
    continue_with: __('Continue with Google', 'acemedia-login-block'),
    signin_with: __('Sign in with Google', 'acemedia-login-block'),
    signup_with: __('Sign up with Google', 'acemedia-login-block'),
};

registerBlockType('acemedia/social-signin', {
    apiVersion: 3,
    title: __('Social sign-in', 'acemedia-login-block'),
    description: __('Google and Discord sign-in buttons. Each shows only when it is set up, and only to visitors who are not logged in.', 'acemedia-login-block'),
    icon: 'groups',
    category: 'widgets',
    keywords: ['google', 'discord', 'login'],
    supports: { html: false, align: ['left', 'center', 'right'], spacing: { margin: true } },
    attributes: {
        showGoogle: { type: 'boolean', default: true },
        showDiscord: { type: 'boolean', default: true },
        discordFirst: { type: 'boolean', default: false },
        googleText: { type: 'string', default: 'continue_with' },
        discordLabel: { type: 'string', default: '' },
        dividerText: { type: 'string', default: '' },
    },
    edit: ({ attributes, setAttributes }) => {
        const { showGoogle, showDiscord, discordFirst, googleText, discordLabel, dividerText } = attributes;
        const google = showGoogle && (
            <div key="google" className="ace-social-signin__editor-google">{GOOGLE_TEXT[googleText] || GOOGLE_TEXT.continue_with}{!state.google && ` (${__('not set up', 'acemedia-login-block')})`}</div>
        );
        const discord = showDiscord && (
            <div key="discord" className="ace-social-signin__discord"><span>{discordLabel || __('Continue with Discord', 'acemedia-login-block')}{!state.discord && ` (${__('not set up', 'acemedia-login-block')})`}</span></div>
        );
        return (
            <div {...useBlockProps()}>
                <InspectorControls>
                    <PanelBody title={__('Providers', 'acemedia-login-block')}>
                        <ToggleControl __nextHasNoMarginBottom label={__('Google', 'acemedia-login-block')} checked={showGoogle} onChange={(value) => setAttributes({ showGoogle: value })} />
                        <ToggleControl __nextHasNoMarginBottom label={__('Discord', 'acemedia-login-block')} checked={showDiscord} onChange={(value) => setAttributes({ showDiscord: value })} />
                        <ToggleControl __nextHasNoMarginBottom label={__('Discord first', 'acemedia-login-block')} checked={discordFirst} onChange={(value) => setAttributes({ discordFirst: value })} />
                    </PanelBody>
                    <PanelBody title={__('Wording', 'acemedia-login-block')}>
                        <SelectControl
                            __nextHasNoMarginBottom
                            label={__('Google button', 'acemedia-login-block')}
                            help={__('Google draws its own button and offers these wordings, in the visitor’s language.', 'acemedia-login-block')}
                            value={googleText}
                            options={Object.entries(GOOGLE_TEXT).map(([value, label]) => ({ value, label }))}
                            onChange={(value) => setAttributes({ googleText: value })}
                        />
                        <TextControl __nextHasNoMarginBottom label={__('Discord button', 'acemedia-login-block')} placeholder={__('Continue with Discord', 'acemedia-login-block')} value={discordLabel} onChange={(value) => setAttributes({ discordLabel: value })} />
                        <TextControl __nextHasNoMarginBottom label={__('Divider text', 'acemedia-login-block')} help={__('For example “or”. Leave empty for no divider.', 'acemedia-login-block')} value={dividerText} onChange={(value) => setAttributes({ dividerText: value })} />
                    </PanelBody>
                </InspectorControls>
                {!state.google && !state.discord && <SetupNotice />}
                <div className="ace-social-signin">
                    {dividerText && <p className="ace-social-signin__divider"><span>{dividerText}</span></p>}
                    <div className="ace-social-signin__buttons">{discordFirst ? [discord, google] : [google, discord]}</div>
                </div>
            </div>
        );
    },
    save: () => null,
});

registerBlockType('acemedia/connected-accounts', {
    apiVersion: 3,
    title: __('Connected accounts', 'acemedia-login-block'),
    description: __('Lets a logged-in member connect or disconnect Google and Discord for signing in. Visitors see nothing.', 'acemedia-login-block'),
    icon: 'admin-links',
    category: 'widgets',
    keywords: ['google', 'discord', 'account'],
    supports: { html: false, spacing: { margin: true } },
    attributes: { heading: { type: 'string', default: '' } },
    edit: ({ attributes, setAttributes }) => (
        <div {...useBlockProps()}>
            <InspectorControls>
                <PanelBody title={__('Connected accounts', 'acemedia-login-block')}>
                    <TextControl __nextHasNoMarginBottom label={__('Heading', 'acemedia-login-block')} help={__('Leave empty for no heading.', 'acemedia-login-block')} value={attributes.heading} onChange={(heading) => setAttributes({ heading })} />
                </PanelBody>
            </InspectorControls>
            {!state.google && !state.discord && <SetupNotice />}
            <div className="ace-connected-accounts">
                {attributes.heading && <h3 className="ace-connected-accounts__heading">{attributes.heading}</h3>}
                <ul className="ace-connected-accounts__list">
                    {[__('Google', 'acemedia-login-block'), __('Discord', 'acemedia-login-block')].map((name) => (
                        <li key={name} className="ace-connected-accounts__row">
                            <span className="ace-connected-accounts__name">{name}</span>
                            <span className="ace-connected-accounts__status">{__('Not connected', 'acemedia-login-block')}</span>
                            <span className="ace-connected-accounts__action">{__('Connect', 'acemedia-login-block')}</span>
                        </li>
                    ))}
                </ul>
            </div>
        </div>
    ),
    save: () => null,
});
