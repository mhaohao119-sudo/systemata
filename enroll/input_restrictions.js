(function() {
    function getFieldText(field) {
        var parts = [
            field.name || '',
            field.id || '',
            field.placeholder || '',
            field.className || ''
        ];

        var group = field.closest ? field.closest('.form-group') : null;
        var label = group ? group.querySelector('label') : null;
        if (label) {
            parts.push(label.textContent || '');
        }

        return parts.join(' ').toLowerCase();
    }

    function shouldSkip(field) {
        var type = (field.type || '').toLowerCase();
        return field.readOnly ||
            field.disabled ||
            ['hidden', 'file', 'date', 'password', 'checkbox', 'radio', 'submit', 'button', 'reset'].indexOf(type) !== -1 ||
            field.closest('.autocomplete-container');
    }

    function applyRule(field, rule) {
        field.dataset.inputRule = rule;

        if (rule === 'letters') {
            field.setAttribute('pattern', "[A-Za-z\\u00D1\\u00F1 .'-]+");
            field.setAttribute('title', 'Letters only');
            field.setAttribute('autocomplete', field.getAttribute('autocomplete') || 'name');
        }

        if (rule === 'digits') {
            field.setAttribute('inputmode', 'numeric');
            field.setAttribute('pattern', '[0-9]*');
            field.setAttribute('title', 'Numbers only');
        }

        if (rule === 'account') {
            field.setAttribute('inputmode', 'numeric');
            field.setAttribute('pattern', '[0-9 -]*');
            field.setAttribute('title', 'Numbers, spaces, and dashes only');
        }

        if (rule === 'contact') {
            field.setAttribute('inputmode', 'tel');
            field.setAttribute('pattern', '[0-9+() -]*');
            field.setAttribute('title', 'Mobile or landline number');
        }

        if (rule === 'decimal') {
            field.setAttribute('inputmode', 'decimal');
            if (field.type !== 'number') {
                field.setAttribute('pattern', '[0-9]+(\\.[0-9]{1,2})?');
            }
            field.setAttribute('min', field.getAttribute('min') || '0');
            field.setAttribute('step', field.getAttribute('step') || '0.01');
            field.setAttribute('title', 'Numbers only');
        }
    }

    function inferRule(field) {
        if (shouldSkip(field)) return '';

        var type = (field.type || '').toLowerCase();
        var text = getFieldText(field);

        if (type === 'email' || type === 'url' || field.tagName.toLowerCase() === 'textarea') return '';
        if (/\b(address|pickup)\b/.test(text)) return '';
        if (type === 'number') return 'decimal';
        if (/\b(amount|cash|fee|tuition|semi annual|semi_annual|quarterly|monthly|payment)\b/.test(text)) return 'decimal';
        if (/\b(phone|mobile|telephone|contact number|contact phone)\b/.test(text)) return 'contact';
        if (/\b(student id|student_id|enrollee id|enrollee_id|id number)\b/.test(text)) return 'digits';
        if (!/\b(account name|gcash_name|bank_account_name)\b/.test(text) && /\b(gcash number|account number|bank account number|reference number)\b/.test(text)) return 'account';
        if (/\b(name|relationship|signature)\b/.test(text) && !/\b(user|username|email|search|reason|notes|address|pickup|employer|medical|allergies|problem|info)\b/.test(text)) return 'letters';

        return '';
    }

    function cleanValue(value, rule) {
        if (rule === 'letters') return value.replace(/[^A-Za-z\u00D1\u00F1 .'-]/g, '');
        if (rule === 'digits') return value.replace(/\D/g, '');
        if (rule === 'account') return value.replace(/[^0-9 -]/g, '');
        if (rule === 'contact') return value.replace(/[^0-9+() -]/g, '');
        if (rule === 'decimal') {
            var cleaned = value.replace(/[^0-9.]/g, '');
            var firstDot = cleaned.indexOf('.');
            if (firstDot !== -1) {
                cleaned = cleaned.slice(0, firstDot + 1) + cleaned.slice(firstDot + 1).replace(/\./g, '');
            }
            return cleaned;
        }
        return value;
    }

    function restrictField(field) {
        var rule = inferRule(field);
        if (!rule) return;

        applyRule(field, rule);

        field.addEventListener('input', function() {
            var cleaned = cleanValue(field.value, rule);
            if (field.value !== cleaned) {
                var cursor = field.selectionStart;
                field.value = cleaned;
                if (typeof cursor === 'number') {
                    field.setSelectionRange(Math.max(cursor - 1, 0), Math.max(cursor - 1, 0));
                }
            }
        });
    }

    function ensureUploadNoticeStyles() {
        if (document.getElementById('upload-notice-styles')) return;

        var style = document.createElement('style');
        style.id = 'upload-notice-styles';
        style.textContent = [
            '.upload-notice {',
            '  background: #f8d7da;',
            '  border-left: 4px solid #dc3545;',
            '  border-radius: 6px;',
            '  color: #721c24;',
            '  font-size: 13px;',
            '  margin-top: 8px;',
            '  padding: 10px 12px;',
            '}'
        ].join('');
        document.head.appendChild(style);
    }

    function showUploadNotice(field, message) {
        ensureUploadNoticeStyles();

        var container = field.closest ? (field.closest('.file-upload') || field.closest('.form-group') || field.parentNode) : field.parentNode;
        if (!container) return;

        var notice = container.querySelector('.upload-notice');
        if (!notice) {
            notice = document.createElement('div');
            notice.className = 'upload-notice';
            field.insertAdjacentElement('afterend', notice);
        }

        notice.textContent = message;
    }

    function clearUploadNotice(field) {
        var container = field.closest ? (field.closest('.file-upload') || field.closest('.form-group') || field.parentNode) : field.parentNode;
        var notice = container ? container.querySelector('.upload-notice') : null;
        if (notice) notice.remove();
    }

    function validateUploadField(field) {
        var file = field.files && field.files[0];
        if (!file) {
            clearUploadNotice(field);
            return true;
        }

        var maxSizeMB = 5;
        var maxSizeBytes = maxSizeMB * 1024 * 1024;
        var allowedExt = ['png', 'pdf', 'jpg', 'jpeg'];
        var extension = file.name.split('.').pop().toLowerCase();

        if (allowedExt.indexOf(extension) === -1) {
            showUploadNotice(field, 'Invalid file type: .' + extension + '. Only PNG, PDF, and JPG files are allowed.');
            field.value = '';
            return false;
        }

        if (file.size > maxSizeBytes) {
            showUploadNotice(field, 'File too large: ' + (file.size / 1024 / 1024).toFixed(2) + 'MB. Maximum file size is 5MB.');
            field.value = '';
            return false;
        }

        clearUploadNotice(field);
        return true;
    }

    function restrictFileField(field) {
        field.setAttribute('accept', '.png,.pdf,.jpg,.jpeg');
        field.addEventListener('change', function() {
            validateUploadField(field);
        });
    }

    document.addEventListener('DOMContentLoaded', function() {
        document.querySelectorAll('input, textarea').forEach(restrictField);
        document.querySelectorAll('input[type="file"]').forEach(restrictFileField);
    });
})();
