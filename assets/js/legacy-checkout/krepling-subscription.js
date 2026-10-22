/**
 * Krepling subscription selector (One-time / Subscribe + plans) for the LEGACY
 * checkout. Ported from krepling-pay-working (assets/js/krepling.js, the
 * kreplingSubscription* block) and adapted to this repo:
 *   - plans are loaded via KreplingLegacyCheckout.api.request('getSubscriptionPlans')
 *     instead of a direct controller.php AJAX call;
 *   - the one-time amount + currency are read from #kpSubscriptionSection data
 *     attributes (self-contained, no dependency on other checkout DOM);
 *   - a MutationObserver re-renders the section after the drawer / order-review
 *     re-injects the panel.
 * The verbatim ported functions come first; adapted overrides (same names, so
 * the later declaration wins) + stubs for working-repo-only helpers follow.
 */
(function (window, $) {
  'use strict';

  if (!$) {
    return;
  }

  var api = (window.KreplingLegacyCheckout && window.KreplingLegacyCheckout.api) || null;

  /* ============== Ported verbatim from krepling-pay-working ============== */
var kreplingSubscriptionState = {
    attempted: false,
    plans: [],
    bestPlan: null,
    selectedMode: 'one_time',
    selectedPlanId: ''
};

function kreplingEscapeHtml(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, function (char) {
        switch (char) {
            case '&':
                return '&amp;';
            case '<':
                return '&lt;';
            case '>':
                return '&gt;';
            case '"':
                return '&quot;';
            default:
                return '&#39;';
        }
    });
}

function getKreplingCurrentCurrencySymbol() {
    var hiddenSymbol = $.trim($('#current_currency_symbol').val() || '');
    if (hiddenSymbol) {
        return hiddenSymbol;
    }

    var visibleSymbol = $.trim($('#current_currency').first().text() || '');
    if (visibleSymbol) {
        return visibleSymbol;
    }

    visibleSymbol = $.trim($('.current_currency_type').first().text() || '');
    return visibleSymbol || '$';
}

function getKreplingCheckoutTotalAmount() {
    var amount = parseFloat($('#krpAmount').val() || '0');
    return isNaN(amount) ? 0 : amount;
}

function formatKreplingCheckoutAmount(amount) {
    var normalizedAmount = parseFloat(amount || 0);
    if (isNaN(normalizedAmount)) {
        normalizedAmount = 0;
    }

    return getKreplingCurrentCurrencySymbol() + normalizedAmount.toFixed(2);
}

function formatKreplingCheckoutMinorAmount(minorAmount) {
    var normalizedMinorAmount = parseInt(minorAmount, 10);
    if (isNaN(normalizedMinorAmount)) {
        normalizedMinorAmount = 0;
    }

    return formatKreplingCheckoutAmount(normalizedMinorAmount / 100);
}

function findKreplingSubscriptionPlan(planId) {
    var normalizedId = $.trim(String(planId || ''));

    for (var index = 0; index < kreplingSubscriptionState.plans.length; index++) {
        if ($.trim(String(kreplingSubscriptionState.plans[index].id || '')) === normalizedId) {
            return kreplingSubscriptionState.plans[index];
        }
    }

    return null;
}

function pickBestKreplingSubscriptionPlan(plans) {
    var bestPlan = null;

    (plans || []).forEach(function (plan) {
        if (!plan) {
            return;
        }

        var planDiscount = parseInt(plan.discount_rule || 0, 10);
        var bestDiscount = parseInt(bestPlan && bestPlan.discount_rule || 0, 10);

        if (
            !bestPlan ||
            planDiscount > bestDiscount
        ) {
            bestPlan = plan;
        }
    });

    return bestPlan;
}

function getSelectedKreplingSubscriptionPlan() {
    return findKreplingSubscriptionPlan(kreplingSubscriptionState.selectedPlanId);
}

// Card mode only runs for ≤3 plans now (>3 uses the native <select>), so every
// plan is shown — no slicing / "Show more".
function getKreplingVisibleSubscriptionPlans() {
    return kreplingSubscriptionState.plans || [];
}

function getKreplingSubscriptionPlanCount(plan) {
    var count = parseInt(plan && (plan.interval_count_display || plan.custom_frequency_number) || 1, 10);
    return isNaN(count) || count < 1 ? 1 : count;
}

function getKreplingSubscriptionPlanUnit(plan) {
    var unit = $.trim(String(plan && (plan.interval_unit || plan.billing_interval) || 'month')).toLowerCase();
    return unit || 'month';
}

function getKreplingSubscriptionPlanUnitLabel(plan) {
    var label = $.trim(String(plan && plan.interval_unit_label || ''));
    if (label) {
        return label;
    }

    switch (getKreplingSubscriptionPlanUnit(plan)) {
        case 'day':
            return 'day';
        case 'week':
            return 'week';
        case 'year':
            return 'year';
        default:
            return 'month';
    }
}

// Number of charges for a fixed-length plan (the gateway's payment_count); 0 = until cancelled.
function getKreplingSubscriptionPlanRawIntervalCount(plan) {
    var count = parseInt(plan && plan.payment_count || 0, 10);
    return isNaN(count) || count < 0 ? 0 : count;
}

// One charge every N billing_interval units (the gateway's interval_count; 0 counts as 1).
function getKreplingSubscriptionPlanPeriodCount(plan) {
    var count = parseInt(plan && plan.interval_count || 1, 10);
    return isNaN(count) || count < 1 ? 1 : count;
}

function getKreplingSubscriptionPlanBillingIntervalUnit(plan, count) {
    var unit = $.trim(String(plan && (plan.billing_interval || plan.interval_unit) || 'month')).toLowerCase();

    switch (unit) {
        case 'day':
            return count === 1 ? 'day' : 'days';
        case 'week':
            return count === 1 ? 'week' : 'weeks';
        case 'year':
            return count === 1 ? 'year' : 'years';
        default:
            return count === 1 ? 'month' : 'months';
    }
}

function getKreplingSubscriptionPlanPriceDisplayUnit(plan) {
    var customFrequencyCount = parseInt(plan && plan.custom_frequency_number || 0, 10);
    var customFrequencyUnit = $.trim(String(plan && plan.custom_frequency_unit || ''));
    var intervalCount = getKreplingSubscriptionPlanRawIntervalCount(plan);
    var billingIntervalSingle = getKreplingSubscriptionPlanBillingIntervalUnit(plan, 1);

    if (!isNaN(customFrequencyCount) && customFrequencyCount > 0 && customFrequencyUnit !== '') {
        return '/ ' + customFrequencyCount + ' ' + customFrequencyUnit;
    }

    if (intervalCount === 0) {
        return '/ ' + billingIntervalSingle;
    }

    return '/ ' + billingIntervalSingle + '. For ' + intervalCount + ' ' + getKreplingSubscriptionPlanBillingIntervalUnit(plan, intervalCount) + '.';
}

function hasKreplingSubscriptionPlanCustomFrequency(plan) {
    var customFrequencyCount = parseInt(plan && plan.custom_frequency_number || 0, 10);
    var customFrequencyUnit = $.trim(String(plan && plan.custom_frequency_unit || ''));

    return !isNaN(customFrequencyCount) && customFrequencyCount > 0 && customFrequencyUnit !== '';
}

function normalizeKreplingSubscriptionPlanCadenceUnit(unit) {
    var normalizedUnit = $.trim(String(unit || '')).toLowerCase();

    switch (normalizedUnit) {
        case 'days':
            return 'day';
        case 'weeks':
            return 'week';
        case 'years':
            return 'year';
        case 'months':
        default:
            return normalizedUnit === '' ? 'month' : normalizedUnit.replace(/s$/, '');
    }
}

function hasKreplingSubscriptionPlanFixedDuration(plan) {
    return getKreplingSubscriptionPlanRawIntervalCount(plan) > 0 && !hasKreplingSubscriptionPlanCustomFrequency(plan);
}

function getKreplingDateMonthName(monthIndex) {
    return [
        'January',
        'February',
        'March',
        'April',
        'May',
        'June',
        'July',
        'August',
        'September',
        'October',
        'November',
        'December'
    ][monthIndex] || '';
}

function getKreplingDateOrdinalSuffix(dayOfMonth) {
    if (dayOfMonth >= 11 && dayOfMonth <= 13) {
        return 'th';
    }

    switch (dayOfMonth % 10) {
        case 1:
            return 'st';
        case 2:
            return 'nd';
        case 3:
            return 'rd';
        default:
            return 'th';
    }
}

function getKreplingDaysInMonth(year, monthIndex) {
    return new Date(year, monthIndex + 1, 0).getDate();
}

function addKreplingDateUnits(baseDate, count, unit) {
    var nextDate = new Date(baseDate.getTime());
    var normalizedCount = parseInt(count || 0, 10);

    if (isNaN(normalizedCount) || normalizedCount <= 0) {
        return nextDate;
    }

    switch (unit) {
        case 'day':
            nextDate.setDate(nextDate.getDate() + normalizedCount);
            return nextDate;
        case 'week':
            nextDate.setDate(nextDate.getDate() + (normalizedCount * 7));
            return nextDate;
        case 'year':
            var baseYearDay = nextDate.getDate();
            nextDate.setDate(1);
            nextDate.setFullYear(nextDate.getFullYear() + normalizedCount);
            nextDate.setDate(Math.min(baseYearDay, getKreplingDaysInMonth(nextDate.getFullYear(), nextDate.getMonth())));
            return nextDate;
        case 'month':
        default:
            var baseMonthDay = nextDate.getDate();
            nextDate.setDate(1);
            nextDate.setMonth(nextDate.getMonth() + normalizedCount);
            nextDate.setDate(Math.min(baseMonthDay, getKreplingDaysInMonth(nextDate.getFullYear(), nextDate.getMonth())));
            return nextDate;
    }
}

function formatKreplingLongDate(dateValue) {
    if (!(dateValue instanceof Date) || isNaN(dateValue.getTime())) {
        return '';
    }

    var dayOfMonth = dateValue.getDate();

    return dayOfMonth +
        getKreplingDateOrdinalSuffix(dayOfMonth) +
        ' ' +
        getKreplingDateMonthName(dateValue.getMonth()) +
        ', ' +
        dateValue.getFullYear();
}

function getKreplingSubscriptionPlanEndDateCopy(plan) {
    if (!hasKreplingSubscriptionPlanFixedDuration(plan)) {
        return '';
    }

    var intervalCount = getKreplingSubscriptionPlanRawIntervalCount(plan);
    var billingInterval = normalizeKreplingSubscriptionPlanCadenceUnit(plan && plan.billing_interval || 'month');
    var endDate = new Date();

    endDate.setHours(0, 0, 0, 0);
    endDate = addKreplingDateUnits(endDate, intervalCount * getKreplingSubscriptionPlanPeriodCount(plan), billingInterval);
    endDate.setDate(endDate.getDate() - 1);

    return 'Ends on ' + formatKreplingLongDate(endDate);
}

function getKreplingSubscriptionPlanChargeCadence(plan) {
    var customFrequencyCount = parseInt(plan && plan.custom_frequency_number || 0, 10);
    var customFrequencyUnit = $.trim(String(plan && plan.custom_frequency_unit || ''));

    if (!isNaN(customFrequencyCount) && customFrequencyCount > 0 && customFrequencyUnit !== '') {
        return {
            count: customFrequencyCount,
            unit: normalizeKreplingSubscriptionPlanCadenceUnit(customFrequencyUnit)
        };
    }

    return {
        count: getKreplingSubscriptionPlanPeriodCount(plan),
        unit: normalizeKreplingSubscriptionPlanCadenceUnit(plan && (plan.billing_interval || plan.interval_unit) || 'month')
    };
}

function getKreplingSubscriptionPlanShortUnitByCadenceUnit(unit) {
    switch (normalizeKreplingSubscriptionPlanCadenceUnit(unit)) {
        case 'day':
            return '/day';
        case 'week':
            return '/week';
        case 'year':
            return '/year';
        default:
            return '/month';
    }
}

function getKreplingSubscriptionPlanShortUnit(plan) {
    var count = getKreplingSubscriptionPlanCount(plan);
    var unit = getKreplingSubscriptionPlanUnit(plan);

    if (count === 1) {
        switch (unit) {
            case 'day':
                return '/day';
            case 'week':
                return '/wk';
            case 'year':
                return '/yr';
            default:
                return '/mo';
        }
    }

    return '/ ' + count + ' ' + getKreplingSubscriptionPlanUnitLabel(plan);
}

function getKreplingSubscriptionPlanCardHeadlineMinor(plan) {
    var priceMinor = getKreplingSubscriptionPlanDisplayMinor(plan);
    var cadence = getKreplingSubscriptionPlanChargeCadence(plan);

    if (hasKreplingSubscriptionPlanCustomFrequency(plan) && cadence.count > 0) {
        return Math.round(priceMinor / cadence.count);
    }

    return priceMinor;
}

function getKreplingSubscriptionPlanCardHeadlineUnit(plan) {
    if (hasKreplingSubscriptionPlanCustomFrequency(plan)) {
        return getKreplingSubscriptionPlanShortUnitByCadenceUnit(getKreplingSubscriptionPlanChargeCadence(plan).unit);
    }

    return getKreplingSubscriptionPlanPriceDisplayUnit(plan);
}

function getKreplingSubscriptionPlanBillingCopy(plan) {
    if (!hasKreplingSubscriptionPlanCustomFrequency(plan)) {
        return '';
    }

    var cadence = getKreplingSubscriptionPlanChargeCadence(plan);
    var unitLabel = getKreplingSubscriptionPlanBillingIntervalUnit({ billing_interval: cadence.unit }, cadence.count);

    return 'Billed ' +
        formatKreplingCheckoutMinorAmount(getKreplingSubscriptionPlanDisplayMinor(plan)) +
        ' every ' +
        cadence.count +
        ' ' +
        unitLabel;
}

function getKreplingSubscriptionPlanCadenceCopy(plan) {
    var cadence = getKreplingSubscriptionPlanChargeCadence(plan);
    var count = cadence.count;
    var label = getKreplingSubscriptionPlanBillingIntervalUnit({ billing_interval: cadence.unit }, count);

    if (count === 1) {
        return 'Every ' + getKreplingSubscriptionPlanBillingIntervalUnit({ billing_interval: cadence.unit }, 1);
    }

    return 'Every ' + count + ' ' + label;
}

function getKreplingCheckoutTotalMinorAmount() {
    return Math.round(getKreplingCheckoutTotalAmount() * 100);
}

function getKreplingSubscriptionPlanDiscountRule(plan) {
    return Math.max(0, Math.min(100, parseInt(plan && plan.discount_rule || 0, 10) || 0));
}

function getKreplingSubscriptionPlanDisplayMinor(plan) {
    var baseMinor = getKreplingCheckoutTotalMinorAmount();
    var discountRule = getKreplingSubscriptionPlanDiscountRule(plan);

    if (baseMinor <= 0 || discountRule <= 0) {
        return baseMinor;
    }

    return Math.round(baseMinor * ((100 - discountRule) / 100));
}

function getKreplingSubscriptionPlanComparisonMinor(plan) {
    var baseMinor = getKreplingCheckoutTotalMinorAmount();
    return getKreplingSubscriptionPlanDiscountRule(plan) > 0 ? baseMinor : 0;
}

function getKreplingSubscriptionPlanAnnualTotalMinor(plan) {
    var cadence = getKreplingSubscriptionPlanChargeCadence(plan);
    var count = cadence.count;
    var unit = cadence.unit;
    var priceMinor = getKreplingSubscriptionPlanDisplayMinor(plan);
    var cyclesPerYear = 0;

    switch (unit) {
        case 'day':
            cyclesPerYear = 365 / count;
            break;
        case 'week':
            cyclesPerYear = 52 / count;
            break;
        case 'month':
            cyclesPerYear = 12 / count;
            break;
        case 'year':
            cyclesPerYear = 1 / count;
            break;
        default:
            cyclesPerYear = 0;
            break;
    }

    if (cyclesPerYear <= 0) {
        return 0;
    }

    return Math.round(priceMinor * cyclesPerYear);
}

function getKreplingSubscriptionPlanFixedDurationTotalMinor(plan) {
    var intervalCount = getKreplingSubscriptionPlanRawIntervalCount(plan);

    if (!hasKreplingSubscriptionPlanFixedDuration(plan) || intervalCount < 1) {
        return 0;
    }

    return Math.round(getKreplingSubscriptionPlanDisplayMinor(plan) * intervalCount);
}

function getKreplingSubscriptionPlanMonthlyEquivalentCopy(plan) {
    var cadence = getKreplingSubscriptionPlanChargeCadence(plan);
    var annualTotalMinor = getKreplingSubscriptionPlanAnnualTotalMinor(plan);

    if (cadence.unit === 'month' || annualTotalMinor <= 0) {
        return '';
    }

    return formatKreplingCheckoutMinorAmount(Math.round(annualTotalMinor / 12)) + ' /mo';
}

function getKreplingSubscriptionPlanTotalCopy(plan) {
    var fixedDurationTotalMinor = getKreplingSubscriptionPlanFixedDurationTotalMinor(plan);
    var annualTotalMinor = getKreplingSubscriptionPlanAnnualTotalMinor(plan);

    if (fixedDurationTotalMinor > 0) {
        return {
            prefix: 'Total:',
            amount: formatKreplingCheckoutMinorAmount(fixedDurationTotalMinor),
            suffix: ''
        };
    }

    if (annualTotalMinor > 0) {
        return {
            prefix: 'Total:',
            amount: formatKreplingCheckoutMinorAmount(annualTotalMinor),
            suffix: '/yr'
        };
    }

    return {
        prefix: 'Total:',
        amount: formatKreplingCheckoutMinorAmount(getKreplingSubscriptionPlanDisplayMinor(plan)),
        suffix: getKreplingSubscriptionPlanShortUnit(plan)
    };
}

function getKreplingSubscriptionPlanConversionNudgeLabel(plan) {
    var rawLabel = $.trim(String(plan && (plan.conversion_nudge_label || '') || ''));
    var normalizedKey = $.trim(String(plan && (plan.conversion_nudge || '') || ''));
    var source = rawLabel || normalizedKey;

    if (!source) {
        return '';
    }

    source = source.replace(/[_-]+/g, ' ').replace(/\s+/g, ' ').trim();

    if (!source || /^(none|null|false|no)$/i.test(source)) {
        return '';
    }

    return source.replace(/\b\w/g, function (character) {
        return character.toUpperCase();
    });
}

function getKreplingSubscriptionPlanSummaryPeriod(plan) {
    var cadence = getKreplingSubscriptionPlanChargeCadence(plan);
    var count = cadence.count;
    var label = getKreplingSubscriptionPlanBillingIntervalUnit({ billing_interval: cadence.unit }, count);

    if (count === 1) {
        return 'per ' + getKreplingSubscriptionPlanBillingIntervalUnit({ billing_interval: cadence.unit }, 1);
    }

    return 'every ' + count + ' ' + label;
}

function syncKreplingSubscriptionPlanInputs(plan) {
    $('#kpSubscriptionMode').val(kreplingSubscriptionState.selectedMode);

    if (!plan) {
        $('#kpSubscriptionPlanId').val('');
        $('#kpSubscriptionPlanName').val('');
        $('#kpSubscriptionPlanPriceMinor').val(0);
        $('#kpSubscriptionPlanIntervalUnit').val('');
        $('#kpSubscriptionPlanIntervalCount').val(1);
        $('#kpSubscriptionPlanDiscountRule').val(0);
        return;
    }

    $('#kpSubscriptionPlanId').val(plan.id || '');
    $('#kpSubscriptionPlanName').val(plan.name || '');
    $('#kpSubscriptionPlanPriceMinor').val(getKreplingSubscriptionPlanDisplayMinor(plan));
    $('#kpSubscriptionPlanIntervalUnit').val(getKreplingSubscriptionPlanUnit(plan));
    $('#kpSubscriptionPlanIntervalCount').val(getKreplingSubscriptionPlanCount(plan));
    $('#kpSubscriptionPlanDiscountRule').val(getKreplingSubscriptionPlanDiscountRule(plan));
}

function setKreplingPrimaryButtonLabel($element, label, useValueProperty) {
    if (!$element.length) {
        return;
    }

    var currentLabel = useValueProperty ? $element.val() : $element.text();
    if (currentLabel === 'Please wait...' || currentLabel === 'Processing...') {
        return;
    }

    if (useValueProperty) {
        $element.val(label);
    } else {
        $element.text(label);
    }
}

function updateKreplingPrimaryButtonLabels() {
    var label = kreplingSubscriptionState.selectedMode === 'subscribe'
        ? 'Pay and subscribe'
        : 'Pay';

    setKreplingPrimaryButtonLabel($('#complete_payment'), label, false);
    setKreplingPrimaryButtonLabel($('#saveCard_payment'), label, false);
    updateKreplingFullPagePayButton();
}

// The full-page checkout's #btnFirstStep is a <button> showing "Pay $X": keep X equal to
// what will be charged now (the discounted subscribe price when a plan is selected).
function updateKreplingFullPagePayButton() {
    var $button = $('#btnFirstStep');
    if (!$button.length || !$button.is('button') || $button.prop('disabled')) {
        return;
    }
    var current = $.trim($button.text());
    if (current === 'Please wait...' || current === 'Processing...' || !/^\S*\s*Pay\b/.test(current) || /Pay now$/.test(current)) {
        return;
    }
    var subscribing = kreplingSubscriptionState.selectedMode === 'subscribe';
    var plan = subscribing ? findKreplingSubscriptionPlan(kreplingSubscriptionState.selectedPlanId) : null;
    var amountMinor = plan ? getKreplingSubscriptionPlanDisplayMinor(plan) : getKreplingCheckoutTotalMinorAmount();
    if (!(amountMinor > 0)) {
        return;
    }
    $button.text('\uD83D\uDD12 Pay ' + formatKreplingCheckoutMinorAmount(amountMinor) + (plan ? ' and subscribe' : ''));
}

function updateKreplingSubscriptionSummaryHelper() {
    var $helper = $('#kpSubscriptionSummaryHelper');
    var selectedPlan = getSelectedKreplingSubscriptionPlan();

    if (!$helper.length || kreplingSubscriptionState.selectedMode !== 'subscribe' || !selectedPlan) {
        $helper.addClass('hideclass').text('');
        return;
    }

    $helper
        .removeClass('hideclass')
        .text('Then ' + formatKreplingCheckoutMinorAmount(getKreplingSubscriptionPlanDisplayMinor(selectedPlan)) + ' ' + getKreplingSubscriptionPlanSummaryPeriod(selectedPlan));
}

function buildKreplingSubscriptionPlanSummaryLabel(plan) {
    if (!plan) {
        return '';
    }

    var price = formatKreplingCheckoutMinorAmount(getKreplingSubscriptionPlanCardHeadlineMinor(plan));
    var unit = $.trim(String(getKreplingSubscriptionPlanCardHeadlineUnit(plan) || ''));
    var discount = getKreplingSubscriptionPlanDiscountRule(plan);
    var label = $.trim(String(plan.name || '')) + ' — ' + price + (unit ? ' ' + unit : '');

    if (discount > 0) {
        label += ' · Save ' + discount + '%';
    }

    return label;
}

// More than 3 plans → a native <select> (the browser/OS dropdown). Each option is
// the plan summary (name — price · Save%); changing it reuses the same selection
// path (setKreplingSubscriptionPlan) the cards use.
function renderKreplingSubscriptionPlanDropdown() {
    var plans = kreplingSubscriptionState.plans || [];
    var selectedPlan = getSelectedKreplingSubscriptionPlan() || plans[0] || null;
    var selectedId = selectedPlan ? String(selectedPlan.id) : '';
    var optionsMarkup = '';

    plans.forEach(function (plan) {
        var planId = String(plan.id);
        optionsMarkup +=
            '<option value="' + kreplingEscapeHtml(planId) + '"' + (planId === selectedId ? ' selected' : '') + '>' +
                kreplingEscapeHtml(buildKreplingSubscriptionPlanSummaryLabel(plan)) +
            '</option>';
    });

    var markup =
        '<div class="kp-subscription-plan-select">' +
            '<select class="kp-subscription-plan-native-select" data-kp-plan-native-select aria-label="Choose a plan">' +
                optionsMarkup +
            '</select>' +
            '<span class="kp-subscription-plan-select-caret" aria-hidden="true"></span>' +
        '</div>';

    $('#kpSubscriptionPlanList').html(markup);
}

function renderKreplingSubscriptionPlanCards() {
    if ((kreplingSubscriptionState.plans || []).length > 3) {
        renderKreplingSubscriptionPlanDropdown();
        return;
    }

    var selectedPlan = getSelectedKreplingSubscriptionPlan();
    var planCardsMarkup = '';
    var visiblePlans = getKreplingVisibleSubscriptionPlans();

    visiblePlans.forEach(function (plan) {
        var isActive = selectedPlan && String(selectedPlan.id) === String(plan.id);
        var discountRule = getKreplingSubscriptionPlanDiscountRule(plan);
        var totalCopy = getKreplingSubscriptionPlanTotalCopy(plan);
        var billingCopy = getKreplingSubscriptionPlanBillingCopy(plan);
        var endDateCopy = getKreplingSubscriptionPlanEndDateCopy(plan);
        var monthlyEquivalentCopy = getKreplingSubscriptionPlanMonthlyEquivalentCopy(plan);
        var descriptionCopy = $.trim(String(plan && plan.description || ''));
        var conversionNudgeLabel = getKreplingSubscriptionPlanConversionNudgeLabel(plan);
        var conversionNudgeMarkup = conversionNudgeLabel !== ''
            ? '<span class="kp-subscription-plan-nudge">' + kreplingEscapeHtml(conversionNudgeLabel) + '</span>'
            : '';
        var descriptionMarkup = descriptionCopy !== ''
            ? '<span class="kp-subscription-plan-description">' + kreplingEscapeHtml(descriptionCopy) + '</span>'
            : '';
        var billingMarkup = billingCopy !== ''
            ? '<span class="kp-subscription-plan-billing-copy">' + kreplingEscapeHtml(billingCopy) + '</span>'
            : '';
        var endDateMarkup = endDateCopy !== ''
            ? '<span class="kp-subscription-plan-end-date">' + kreplingEscapeHtml(endDateCopy) + '</span>'
            : '';
        var monthlyEquivalentMarkup = monthlyEquivalentCopy !== ''
            ? '<span class="kp-subscription-plan-monthly-copy">' + kreplingEscapeHtml(monthlyEquivalentCopy) + '</span>'
            : '';
        var totalUnitMarkup = totalCopy.suffix !== ''
            ? '<span class="kp-subscription-plan-total-unit">' + kreplingEscapeHtml(totalCopy.suffix) + '</span>'
            : '';
        var savePillMarkup = discountRule > 0
            ? '<span class="kp-subscription-plan-save">Save ' + kreplingEscapeHtml(discountRule) + '%</span>'
            : '';

        planCardsMarkup +=
            '<button type="button" class="kp-subscription-plan-card' + (isActive ? ' is-active' : '') + '" data-plan-id="' + kreplingEscapeHtml(plan.id) + '">' +
                '<span class="kp-subscription-plan-copy">' +
                    conversionNudgeMarkup +
                    '<span class="kp-subscription-plan-name">' + kreplingEscapeHtml(plan.name) + '</span>' +
                    descriptionMarkup +
                    '<span class="kp-subscription-plan-price-row">' +
                        '<span class="kp-subscription-plan-price">' + kreplingEscapeHtml(formatKreplingCheckoutMinorAmount(getKreplingSubscriptionPlanCardHeadlineMinor(plan))) + '</span>' +
                        '<span class="kp-subscription-plan-unit">' + kreplingEscapeHtml(getKreplingSubscriptionPlanCardHeadlineUnit(plan)) + '</span>' +
                    '</span>' +
                    billingMarkup +
                    endDateMarkup +
                    monthlyEquivalentMarkup +
                    '<span class="kp-subscription-plan-meta">' +
                        '<span class="kp-subscription-plan-total-label">' + kreplingEscapeHtml(totalCopy.prefix) + '</span>' +
                        '<span class="kp-subscription-plan-total-amount">' + kreplingEscapeHtml(totalCopy.amount) + '</span>' +
                        totalUnitMarkup +
                    '</span>' +
                '</span>' +
                '<span class="kp-subscription-plan-actions">' +
                    savePillMarkup +
                    '<span class="kp-subscription-plan-radio' + (isActive ? ' is-active' : '') + '" aria-hidden="true"></span>' +
                '</span>' +
            '</button>';
    });

    $('#kpSubscriptionPlanList').html(planCardsMarkup);
}

function setKreplingSubscriptionPlansPanelExpanded(isExpanded) {
    var $panel = $('#kpSubscriptionPlansPanel');
    var $subscribeCard = $('#kpSubscribeModeCard');

    if (!$panel.length || !$subscribeCard.length) {
        return;
    }

    var panelElement = $panel.get(0);
    var targetHeight = panelElement ? panelElement.scrollHeight : 0;

    $panel
        .css('--kp-subscription-plan-panel-height', targetHeight + 'px')
        .attr('aria-hidden', isExpanded ? 'false' : 'true');

    $subscribeCard
        .toggleClass('is-active', isExpanded)
        .toggleClass('is-expanded', isExpanded);
}

function renderKreplingSubscriptionSection() {
    var $section = $('#kpSubscriptionSection');
    var selectedPlan = getSelectedKreplingSubscriptionPlan();
    var displayPlan = selectedPlan || kreplingSubscriptionState.bestPlan || kreplingSubscriptionState.plans[0] || null;
    var bestPlanDiscount = getKreplingSubscriptionPlanDiscountRule(kreplingSubscriptionState.bestPlan);
    var displayPlanPriceMinor = getKreplingSubscriptionPlanDisplayMinor(displayPlan);
    var comparisonPriceMinor = getKreplingSubscriptionPlanComparisonMinor(displayPlan);

    if (!$section.length) {
        return;
    }

    $('#kpOneTimeAmount').text(formatKreplingCheckoutAmount(getKreplingCheckoutTotalAmount()));

    if (!kreplingSubscriptionState.plans.length || !displayPlan) {
        syncKreplingSubscriptionPlanInputs(null);
        $section.addClass('hideclass');
        setKreplingSubscriptionPlansPanelExpanded(false);
        $('#kpBestPlanSavePill').addClass('hideclass').text('');
        $('#kpSubscribeAmount').text('');
        $('#kpSubscribeCompareAmount').addClass('hideclass').text('');
        syncKreplingGuestSavePaymentToggle();
        updateKreplingSubscriptionSummaryHelper();
        updateKreplingPrimaryButtonLabels();
        return;
    }

    if (!selectedPlan && displayPlan.id) {
        kreplingSubscriptionState.selectedPlanId = displayPlan.id;
        selectedPlan = displayPlan;
    }

    $section.removeClass('hideclass');
    $('#kpSubscribeAmount').text(formatKreplingCheckoutMinorAmount(displayPlanPriceMinor));

    if (bestPlanDiscount > 0) {
        $('#kpBestPlanSavePill').removeClass('hideclass').text('Save ' + bestPlanDiscount + '%');
    } else {
        $('#kpBestPlanSavePill').addClass('hideclass').text('');
    }

    if (comparisonPriceMinor > displayPlanPriceMinor) {
        $('#kpSubscribeCompareAmount')
            .removeClass('hideclass')
            .text(formatKreplingCheckoutMinorAmount(comparisonPriceMinor));
    } else {
        $('#kpSubscribeCompareAmount').addClass('hideclass').text('');
    }

    $('.kp-subscription-mode').removeClass('is-active').attr('aria-pressed', 'false');
    $('.kp-subscription-mode[data-subscription-mode="' + kreplingSubscriptionState.selectedMode + '"]')
        .addClass('is-active')
        .attr('aria-pressed', 'true');

    syncKreplingSubscriptionPlanInputs(selectedPlan);
    renderKreplingSubscriptionPlanCards();
    setKreplingSubscriptionPlansPanelExpanded(kreplingSubscriptionState.selectedMode === 'subscribe');
    syncKreplingGuestSavePaymentToggle();
    updateKreplingSubscriptionSummaryHelper();
    updateKreplingPrimaryButtonLabels();
    updateKreplingAuthenticatedPaymentModeUi();
}

function setKreplingSubscriptionMode(mode) {
    var normalizedMode = mode === 'subscribe' ? 'subscribe' : 'one_time';

    if (normalizedMode === 'subscribe' && !kreplingSubscriptionState.plans.length) {
        normalizedMode = 'one_time';
    }

    if (normalizedMode === 'subscribe' && !getSelectedKreplingSubscriptionPlan()) {
        var defaultPlan = kreplingSubscriptionState.bestPlan || kreplingSubscriptionState.plans[0] || null;
        if (defaultPlan && defaultPlan.id) {
            kreplingSubscriptionState.selectedPlanId = defaultPlan.id;
        }
    }

    kreplingSubscriptionState.selectedMode = normalizedMode;
    renderKreplingSubscriptionSection();
}

function setKreplingSubscriptionPlan(planId) {
    var plan = findKreplingSubscriptionPlan(planId);

    if (!plan) {
        return;
    }

    kreplingSubscriptionState.selectedPlanId = plan.id;
    renderKreplingSubscriptionSection();
}

function getKreplingSubscriptionAjaxPayload() {
    return {
        subscription_mode: $('#kpSubscriptionMode').val() || kreplingSubscriptionState.selectedMode || 'one_time',
        subscription_plan_id: $('#kpSubscriptionPlanId').val() || '',
        subscription_plan_name: $('#kpSubscriptionPlanName').val() || '',
        subscription_plan_price_minor: $('#kpSubscriptionPlanPriceMinor').val() || 0,
        subscription_plan_interval_unit: $('#kpSubscriptionPlanIntervalUnit').val() || '',
        subscription_plan_interval_count: $('#kpSubscriptionPlanIntervalCount').val() || 1,
        subscription_plan_discount_rule: $('#kpSubscriptionPlanDiscountRule').val() || 0
    };
}

function validateKreplingSubscriptionSelection(sectionSelector) {
    var mode = $('#kpSubscriptionMode').val() || kreplingSubscriptionState.selectedMode || 'one_time';

    if (mode !== 'subscribe') {
        return true;
    }

    if (!getSelectedKreplingSubscriptionPlan()) {
        showKreplingCheckoutSectionError(sectionSelector, 'Select a subscription plan.');
        return false;
    }

    return true;
}

function loadKreplingSubscriptionPlans() {
    if (!$('#kpSubscriptionSection').length || kreplingSubscriptionState.attempted) {
        renderKreplingSubscriptionSection();
        return;
    }

    kreplingSubscriptionState.attempted = true;

    $.ajax({
        url: kreplingControllerUrl(),
        type: 'POST',
        dataType: 'json',
        data: {
            action: 'getSubscriptionPlans',
            _wpnonce: parseData.krepling_nonce || parseData.csrf_nonce
        },
        success: function (response) {
            window.kreplingSubscriptionPlansLastResponse = response;

            if (
                !response ||
                parseInt(response.status, 10) !== 1 ||
                !Array.isArray(response.plans) ||
                !response.plans.length
            ) {
                console.warn('[KREPLING] Subscription plans failed to load', response);
                renderKreplingSubscriptionSection();
                return;
            }

            kreplingSubscriptionState.plans = response.plans;
            kreplingSubscriptionState.bestPlan = response.best_plan || pickBestKreplingSubscriptionPlan(response.plans);

            if (!kreplingSubscriptionState.bestPlan) {
                kreplingSubscriptionState.bestPlan = pickBestKreplingSubscriptionPlan(response.plans);
            }

            var initialPlan = kreplingSubscriptionState.bestPlan || response.plans[0];
            kreplingSubscriptionState.selectedPlanId = initialPlan && initialPlan.id ? initialPlan.id : '';
            renderKreplingSubscriptionSection();
        },
        error: function (xhr, status, errorThrown) {
            window.kreplingSubscriptionPlansLastError = {
                status: status,
                errorThrown: errorThrown,
                httpStatus: xhr && xhr.status,
                responseText: xhr && xhr.responseText
            };
            console.warn('[KREPLING] Subscription plans request error', window.kreplingSubscriptionPlansLastError);
            renderKreplingSubscriptionSection();
        }
    });
}

$(document).on('click', '.kp-subscription-mode', function () {
    setKreplingSubscriptionMode($(this).data('subscription-mode'));
});

$(document).on('click', '.kp-subscription-plan-card', function () {
    setKreplingSubscriptionPlan($(this).data('plan-id'));
    setKreplingSubscriptionMode('subscribe');
});

// >3-plan native <select>: choosing a plan reuses the same selection path as the
// cards; the section re-renders with the new plan reflected + hidden inputs synced.
$(document).on('change', '[data-kp-plan-native-select]', function () {
    setKreplingSubscriptionPlan($(this).val());
    setKreplingSubscriptionMode('subscribe');
});

  /* ===================== Adapted overrides + stubs ===================== */

  /* Working-repo-only helpers that this repo does not have — safe no-ops. */
  function showKreplingCheckoutSectionError(sectionSelector, message) {}
  function syncKreplingGuestSavePaymentToggle() {}
  function updateKreplingAuthenticatedPaymentModeUi() {}

  /* Amount + currency come from the section's data attributes (server-rendered
   * from the cart total), not the working repo's #krpAmount / currency DOM. */
  function getKreplingCurrentCurrencySymbol() {
    var symbol = $.trim($('#kpSubscriptionSection').attr('data-kp-currency-symbol') || '');
    return symbol || '$';
  }

  function getKreplingCheckoutTotalAmount() {
    var amount = parseFloat($('#kpSubscriptionSection').attr('data-kp-one-time-total') || '0');
    return isNaN(amount) ? 0 : amount;
  }

  /* Load plans through this repo's dispatcher (action getSubscriptionPlans). */
  function loadKreplingSubscriptionPlans() {
    if (!$('#kpSubscriptionSection').length) {
      return;
    }

    if (kreplingSubscriptionState.attempted) {
      renderKreplingSubscriptionSection();
      return;
    }

    kreplingSubscriptionState.attempted = true;

    if (!api || typeof api.request !== 'function') {
      renderKreplingSubscriptionSection();
      return;
    }

    api.request('getSubscriptionPlans', {})
      .done(function (response) {
        window.kreplingSubscriptionPlansLastResponse = response;

        if (
          !response ||
          parseInt(response.status, 10) !== 1 ||
          !Array.isArray(response.plans) ||
          !response.plans.length
        ) {
          renderKreplingSubscriptionSection();
          return;
        }

        kreplingSubscriptionState.plans = response.plans;
        kreplingSubscriptionState.bestPlan = response.best_plan || pickBestKreplingSubscriptionPlan(response.plans);

        if (!kreplingSubscriptionState.bestPlan) {
          kreplingSubscriptionState.bestPlan = pickBestKreplingSubscriptionPlan(response.plans);
        }

        var initialPlan = kreplingSubscriptionState.bestPlan || response.plans[0];
        kreplingSubscriptionState.selectedPlanId = initialPlan && initialPlan.id ? initialPlan.id : '';

        /* Industry-driven default (Krepling portal's "Health & Supplements"
         * checkout theme): default new shoppers into Subscribe once plans
         * have actually loaded, instead of the usual One-time default. */
        if ($('#kpSubscriptionSection').attr('data-kp-default-subscription-mode') === 'subscribe') {
            kreplingSubscriptionState.selectedMode = 'subscribe';
        }

        renderKreplingSubscriptionSection();
      })
      .fail(function () {
        renderKreplingSubscriptionSection();
      });
  }

  /* ============================== Boot ============================== */
  function bootKreplingSubscription() {
    loadKreplingSubscriptionPlans();
  }

  $(document).ready(bootKreplingSubscription);
  $(window).on('load', bootKreplingSubscription);

  /* Re-render when the section is (re-)injected — the drawer AJAX render and
   * WooCommerce's order-review refresh replace the panel. Plans are cached in
   * state, so this just repaints the fresh section. */
  if (window.MutationObserver) {
    var kpSubObserver = new window.MutationObserver(function (mutations) {
      var i;
      var j;
      for (i = 0; i < mutations.length; i++) {
        var added = mutations[i].addedNodes || [];
        for (j = 0; j < added.length; j++) {
          var node = added[j];
          if (
            node && node.nodeType === 1 &&
            (node.id === 'kpSubscriptionSection' ||
              (typeof node.querySelector === 'function' && node.querySelector('#kpSubscriptionSection')))
          ) {
            bootKreplingSubscription();
            return;
          }
        }
      }
    });

    if (document.body) {
      kpSubObserver.observe(document.body, { childList: true, subtree: true });
    }
  }
})(window, typeof jQuery !== 'undefined' ? jQuery : null);
