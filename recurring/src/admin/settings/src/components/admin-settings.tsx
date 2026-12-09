import React, { useRef, useState } from 'react';
import { gettext, isVippsBlue, isFieldVisible } from '../lib/wp-data';
import { useHash } from '../hooks/use-hash';
import { expressPlacements, useWP } from '../wp-options-provider';
import { WPButton, WPForm } from './form-elements';
import { NotificationBanner, NotificationBannerProps } from './notification-banner';
import { OptionsFormField } from './options-form-field';
import { SettingsTab, Tabs } from './tabs';
import { Collapsible } from './collapsible';

const orderStatusKeys = ['default_reserved_charge_status', 'default_renewal_status', 'transition_renewals_to_completed'];

/** The Login/Payment settings shell, fed by this gateway's own field definitions. */
export function AdminSettings(): JSX.Element {
  const { settings, values, isDirty, submitChanges } = useWP();
  const [activeTab, setActiveTab] = useHash('general');
  const [isLoading, setIsLoading] = useState(false);
  const [banner, setBanner] = useState<NotificationBannerProps | null>(null);
  const [expressPlacementOpen, setExpressPlacementOpen] = useState(false);
  const saving = useRef(false);
  const notice = useRef<HTMLDivElement>(null);
  const useBlue = isVippsBlue(settings.branding.merged, values);

  // Match Payment and Login: keep the enable switch and API keys available
  // while the gateway is disabled, and reveal the other tabs immediately
  // when an administrator turns it back on.
  const gatewayEnabled = values.enabled === 'yes';
  const visibleSections = settings.sections.filter((section) => gatewayEnabled || ['general', 'keys'].includes(section.id));
  const tabs: SettingsTab[] = visibleSections.map((section) => ({ id: section.id, title: section.title, fields: Object.keys(section.fields) }));
  const selected = visibleSections.find((section) => section.id === activeTab) ?? visibleSections[0];

  // Keep the capture preference when the field is hidden.
  const visibleFields = Object.entries(selected.fields).filter(([key]) =>
    (gatewayEnabled || selected.id !== 'general' || key === 'enabled') &&
    isFieldVisible(key, settings.branding.merged, values)
  );

  const productionKeys = visibleFields.filter(([key]) => !key.startsWith('test_'));
  const testKeys = visibleFields.filter(([key]) => key.startsWith('test_'));
  const orderStatusFields = selected.id === 'general' ? visibleFields.filter(([key]) => orderStatusKeys.includes(key)) : [];
  const expressAdvanced = ['express_include_cart', 'express_terms', 'express_cleanup_abandoned_orders'];

  async function handleSave(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (saving.current) return;
    saving.current = true;
    setIsLoading(true);
    setBanner(null);
    try {
      const result = await submitChanges();
      if (!result.saved || result.form_errors?.length) {
        setBanner({ variant: 'error', text: result.form_errors?.length ? result.form_errors : gettext('save_failed') });
      } else if (!result.connection_ok) {
        setBanner({ variant: 'warning', text: gettext('connection_failed') });
      } else {
        setBanner({ variant: 'success', text: gettext('settings_saved') });
      }
    } catch (error) {
      setBanner({ variant: 'error', text: error instanceof Error ? error.message : gettext('save_failed') });
    } finally {
      saving.current = false;
      setIsLoading(false);
      window.requestAnimationFrame(() => notice.current?.focus());
    }
  }

  return <div className={`vipps-settings-shell${useBlue ? ' Blue' : ''}`}>
    <header className="vipps-settings-header"><h1>{settings.branding.company_name}</h1><p className="vipps-recurring-subtitle">{gettext('page_title')}</p></header>
    {banner && <div className="vipps-settings-notices" role="status" tabIndex={-1} ref={notice}>
      <NotificationBanner {...banner} />
    </div>}
    <WPForm onSubmit={handleSave} className="vippsAdminSettings" aria-busy={isLoading}
      onChange={() => setBanner(null)}>
      <div className="vipps-settings-layout">
        <nav className="vipps-settings-navigation" aria-label={gettext('page_title')}>
          <Tabs tabs={tabs} activeTab={selected.id} onTabChange={setActiveTab} />
        </nav>
        <div className="vipps-settings-content">
          <section className="vipps-settings-panel" id="vipps-recurring-tab-panel" role="tabpanel"
            aria-labelledby={`vipps-recurring-tab-${selected.id}`} tabIndex={0}>
            <h2>{selected.title}</h2>
            {selected.description && <p className="vipps-mobilepay-react-tab-description" dangerouslySetInnerHTML={{ __html: selected.description }} />}
            {selected.id === 'keys' ? <div>
              <Collapsible title={gettext('production_keys_section')}>
                <fieldset className="vipps-recurring-fields">
                  {productionKeys.map(([key, field]) => <OptionsFormField key={key} name={key} field={field} />)}
                </fieldset>
              </Collapsible>
              {testKeys.length > 0 && <Collapsible title={gettext('test_keys_section')}>
                <fieldset className="vipps-recurring-fields">
                  {testKeys.map(([key, field]) => <OptionsFormField key={key} name={key} field={field} />)}
                </fieldset>
              </Collapsible>}
            </div> : selected.id === 'express' ? <fieldset className="vipps-recurring-fields">
              <div className="vipps-mobilepay-react-express-group">
                {visibleFields.filter(([key]) => key === 'express_enabled').map(([key, field]) =>
                  <OptionsFormField key={key} name={key} field={field} trailingAction={
                    <button type="button" className="vipps-mobilepay-react-overrides-toggle"
                      aria-label={gettext('express_placement')} title={gettext('express_placement')}
                      aria-expanded={expressPlacementOpen} aria-controls="vipps-recurring-express-overrides"
                      onClick={() => setExpressPlacementOpen((open) => !open)}>
                      <span className="vipps-mobilepay-react-overrides-chevron" aria-hidden="true" />
                    </button>
                  } />)}
                <div id="vipps-recurring-express-overrides" className="vipps-mobilepay-react-express-overrides" hidden={!expressPlacementOpen}>
                  <div className="vipps-mobilepay-react-express-overrides-heading">{gettext('express_placement')}</div>
                  {expressPlacements.map((key) => {
                    const field = selected.fields[key];
                    return field && <OptionsFormField key={key} name={key} field={field} />;
                  })}
                </div>
              </div>
              {values.express_enabled === 'yes' && <>
                {visibleFields.filter(([key]) => key !== 'express_enabled' && !expressPlacements.includes(key) && !expressAdvanced.includes(key))
                  .map(([key, field]) => <OptionsFormField key={key} name={key} field={field} />)}
                <Collapsible title={gettext('express_advanced_section')}>
                  {visibleFields.filter(([key]) => expressAdvanced.includes(key))
                    .map(([key, field]) => <OptionsFormField key={key} name={key} field={field} />)}
                </Collapsible>
              </>}
            </fieldset> : <fieldset className="vipps-recurring-fields">
              {visibleFields.map(([key, field]) => {
                if (key === orderStatusFields[0]?.[0]) {
                  return <Collapsible key={key} title={gettext('order_status_section')}>
                    {orderStatusFields.map(([statusKey, statusField]) => <OptionsFormField key={statusKey} name={statusKey} field={statusField} />)}
                  </Collapsible>;
                }

                if (orderStatusFields.some(([statusKey]) => statusKey === key)) return null;

				return <OptionsFormField key={key} name={key} field={field} />;
              })}
            </fieldset>}
          </section>
          <div className="vipps-mobilepay-react-save-section">
            {isDirty && <span className="vipps-recurring-unsaved">{gettext('unsaved_changes')}</span>}
            <WPButton type="submit" variant="primary" isLoading={isLoading}>{gettext('save_changes')}</WPButton>
          </div>
        </div>
      </div>
    </WPForm>
  </div>;
}
