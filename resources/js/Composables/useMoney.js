import { usePage } from '@inertiajs/vue3';
import { useTrans } from './useTrans';

/**
 * Amounts in the installation's currency (MASMARI_CURRENCY, shared as
 * appSettings.currency). The symbol is translatable as `currency.<CODE>`.
 */
export function useMoney() {
    const page = usePage();
    const { t } = useTrans();

    const unit = () => {
        const code = page.props.appSettings?.currency || 'USD';
        return t(`currency.${code}`, code);
    };
    const money = (n) => `${Number(n || 0).toLocaleString('en-US')} ${unit()}`;

    return { money, unit };
}
