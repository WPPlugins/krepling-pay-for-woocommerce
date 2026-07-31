(function (window) {
  'use strict';

  // Single source of truth for full-name parsing + validation, shared by the
  // guest checkout contact field (contact.js) and the Sign-in "Create account"
  // name field (auth-mode.js) so both enforce identical rules.
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};

  // Split a full name into first + last (the last whitespace-separated token is
  // the last name; everything before it is the first name).
  function parseFullName(value) {
    var normalized = String(value || '').trim();

    if (!normalized) {
      return { firstName: '', lastName: '' };
    }

    var parts = normalized.split(/\s+/);

    if (parts.length === 1) {
      return { firstName: parts[0], lastName: '' };
    }

    var lastName = parts.pop() || '';
    return { firstName: parts.join(' '), lastName: lastName };
  }

  // A valid full name: a first AND last name, letters (any script) with only
  // spaces / apostrophes / hyphens between them — no numbers or other symbols.
  function isValidLegacyFullName(value) {
    return /^[\p{L}]+(?:[ '-][\p{L}]+)+$/u.test(String(value || '').trim());
  }

  // Convenience validator: returns an error message (the guest-checkout wording)
  // or '' when the name is valid.
  function validateFullName(fullName) {
    var parsed = parseFullName(fullName);

    if (!parsed.firstName || !parsed.lastName) {
      return 'Enter your full name';
    }

    var normalized = [parsed.firstName, parsed.lastName].filter(Boolean).join(' ').trim();
    if (!isValidLegacyFullName(normalized)) {
      return 'Enter a valid name. Avoid using numbers or special symbols';
    }

    return '';
  }

  namespace.nameUtils = {
    parseFullName: parseFullName,
    isValidLegacyFullName: isValidLegacyFullName,
    validateFullName: validateFullName
  };
})(window);
