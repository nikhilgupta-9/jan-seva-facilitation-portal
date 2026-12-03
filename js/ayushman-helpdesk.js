/**
 * js/ayushman-helpdesk.js
 * Ayushman Bharat Help Desk & Digital Health Smart ID
 * Modular JavaScript: Smooth AJAX Submission, Client Validation, Live Previews & Language Switcher
 */

(function () {
    'use strict';

    // 1. DOM Ready Initialization
    document.addEventListener('DOMContentLoaded', function () {
        initLanguageSwitcher();
        initAadhaarFormatter();
        initMobileSanitizer();
        initDocumentTiles();
        initAjaxFormSubmission();
    });

    // 2. Bilingual Language Switcher (EN <-> HI)
    function initLanguageSwitcher() {
        const buttons = document.querySelectorAll('.ayush-lang-switch .lang-toggle-btn');
        if (!buttons.length) return;

        buttons.forEach(function (btn) {
            btn.addEventListener('click', function () {
                const lang = this.getAttribute('data-lang-val');
                buttons.forEach(b => b.classList.remove('active'));
                this.classList.add('active');
                setLanguage(lang);
            });
        });
    }

    window.setLanguage = function (lang) {
        document.documentElement.setAttribute('lang', lang);

        // Update text nodes with data-hi and data-en
        const translatable = document.querySelectorAll('[data-en][data-hi]');
        translatable.forEach(function (el) {
            const val = el.getAttribute('data-' + lang);
            if (val) {
                el.innerHTML = val;
            }
        });

        // Update inputs with data-hi-placeholder and data-en-placeholder
        const placeholders = document.querySelectorAll('[data-en-placeholder][data-hi-placeholder]');
        placeholders.forEach(function (input) {
            const ph = input.getAttribute('data-' + lang + '-placeholder');
            if (ph) {
                input.setAttribute('placeholder', ph);
            }
        });
    };

    // 3. Collapsible Quick Guide Toggle
    window.toggleAyushGuide = function () {
        const body = document.getElementById('ayush-guide-body');
        const icon = document.getElementById('guide-toggle-icon');
        const txt = document.getElementById('guide-toggle-txt');
        if (!body) return;

        const isHidden = (body.style.display === 'none' || !body.style.display);
        body.style.display = isHidden ? 'block' : 'none';

        if (icon) {
            icon.className = isHidden ? 'fas fa-chevron-up ms-1' : 'fas fa-chevron-down ms-1';
        }
        if (txt) {
            const isHi = (document.documentElement.getAttribute('lang') === 'hi');
            txt.innerText = isHidden ? (isHi ? 'विवरण छिपाएं' : 'Hide Details') : (isHi ? 'विवरण देखें' : 'View Details');
        }
    };

    // 4. Aadhaar Auto-Spacing Formatter (XXXX XXXX XXXX)
    function initAadhaarFormatter() {
        const aadhaarInput = document.getElementById('aadhaar_input');
        if (!aadhaarInput) return;

        aadhaarInput.addEventListener('input', function () {
            let val = this.value.replace(/\D/g, '');
            if (val.length > 12) {
                val = val.substring(0, 12);
            }
            const parts = [];
            for (let i = 0; i < val.length; i += 4) {
                parts.push(val.substring(i, i + 4));
            }
            this.value = parts.join(' ');
        });
    }

    // 5. Mobile Number Sanitizer (10 Digits)
    function initMobileSanitizer() {
        const mobileInput = document.getElementById('mobile');
        if (!mobileInput) return;

        const sendButton = document.getElementById('send-mobile-otp');
        const verifyButton = document.getElementById('verify-mobile-otp');
        const otpPanel = document.getElementById('mobile-otp-panel');
        const otpInput = document.getElementById('mobile-otp');
        const status = document.getElementById('mobile-verification-status');
        const csrfToken = document.querySelector('#ayushman-form input[name="csrf_token"]');
        let verifiedPhone = '';

        mobileInput.addEventListener('input', function () {
            this.value = this.value.replace(/\D/g, '').substring(0, 10);
            if (this.value !== verifiedPhone) {
                verifiedPhone = '';
                window.ayushmanVerifiedPhone = '';
                if (otpPanel) otpPanel.style.display = 'none';
                if (status) {
                    status.textContent = '';
                    status.className = 'text-muted';
                }
            }
        });

        if (!sendButton || !verifyButton || !otpPanel || !otpInput || !csrfToken) return;

        sendButton.addEventListener('click', function () {
            const phone = mobileInput.value;
            if (!/^[6-9][0-9]{9}$/.test(phone)) {
                status.textContent = 'Enter a valid 10-digit mobile number first.';
                status.className = 'text-danger';
                return;
            }

            sendButton.disabled = true;
            sendButton.textContent = 'Sending...';
            postMobileOtp({ action: 'send', phone: phone, csrf_token: csrfToken.value })
                .then(function (result) {
                    otpPanel.style.display = 'block';
                    otpInput.focus();
                    if (result.delivery_mode === 'onscreen_fallback' && result.fallback_otp) {
                        status.textContent = result.message + ' Temporary OTP: ' + result.fallback_otp;
                        status.className = 'text-warning';
                    } else if (result.test_mode && result.demo_otp) {
                        status.textContent = result.message + ' Test OTP: ' + result.demo_otp;
                        status.className = 'text-success';
                    } else {
                        status.textContent = result.message;
                        status.className = 'text-success';
                    }
                })
                .catch(function (error) {
                    status.textContent = error.message;
                    status.className = 'text-danger';
                })
                .finally(function () {
                    sendButton.disabled = false;
                    sendButton.textContent = 'Send OTP';
                });
        });

        verifyButton.addEventListener('click', function () {
            const phone = mobileInput.value;
            const otp = otpInput.value.replace(/\D/g, '');
            if (!/^[0-9]{6}$/.test(otp)) {
                status.textContent = 'Enter the 6-digit OTP.';
                status.className = 'text-danger';
                return;
            }

            verifyButton.disabled = true;
            postMobileOtp({ action: 'verify', phone: phone, otp: otp, csrf_token: csrfToken.value })
                .then(function (result) {
                    verifiedPhone = phone;
                    window.ayushmanVerifiedPhone = phone;
                    status.textContent = result.message;
                    status.className = 'text-success';
                    otpPanel.style.display = 'none';
                })
                .catch(function (error) {
                    status.textContent = error.message;
                    status.className = 'text-danger';
                })
                .finally(function () {
                    verifyButton.disabled = false;
                });
        });

        function postMobileOtp(data) {
            const url = new URL('ayushman_mobile_otp.php', document.querySelector('#ayushman-form').action.replace('submit_ayushman.php', ''));
            return fetch(url.toString(), {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
                body: new URLSearchParams(data).toString(),
            }).then(function (response) {
                return response.json().then(function (result) {
                    if (!response.ok || !result.success) {
                        throw new Error(result.message || 'OTP request failed.');
                    }
                    return result;
                });
            });
        }
    }

    // 6. Live Photo Preview
    window.previewCitizenPhoto = function (input) {
        if (!input.files || !input.files[0]) return;
        const file = input.files[0];

        if (file.size > 10 * 1024 * 1024) {
            alert('फोटो का आकार 10MB से अधिक नहीं होना चाहिए (Photo must be under 10MB)!');
            input.value = '';
            return;
        }

        const reader = new FileReader();
        reader.onload = function (e) {
            const img = document.getElementById('photo-img-preview');
            const wrap = document.getElementById('photo-preview-wrap');
            const nameEl = document.getElementById('photo-file-name');
            const tile = document.getElementById('photo-tile');

            if (img) {
                img.src = e.target.result;
                img.style.display = 'block';
            }
            if (wrap) wrap.style.display = 'none';
            if (nameEl) {
                nameEl.innerText = file.name + ' (' + (file.size / 1024).toFixed(1) + ' KB)';
                nameEl.style.display = 'inline-block';
            }
            if (tile) tile.classList.add('has-file');
        };
        reader.readAsDataURL(file);
    };

    // 7. Live Camera Capture Integration
    window.captureCitizenPhotoFromCamera = function (cameraInput) {
        if (!cameraInput.files || !cameraInput.files[0]) return;
        const file = cameraInput.files[0];
        const mainInput = document.getElementById('photo_input');

        if (mainInput && window.DataTransfer) {
            const dt = new DataTransfer();
            dt.items.add(file);
            mainInput.files = dt.files;
            window.previewCitizenPhoto(mainInput);
        } else {
            window.previewCitizenPhoto(cameraInput);
        }
    };

    // 8. Document Upload Tiles Preview
    function initDocumentTiles() {
        const tiles = [
            { inputId: 'abha_input', tileId: 'abha-tile', nameId: 'abha-file-name' },
            { inputId: 'ayush_card_input', tileId: 'ayush-tile', nameId: 'ayush-file-name' },
            { inputId: 'ration_input', tileId: 'ration-tile', nameId: 'ration-file-name' },
            { inputId: 'bocw_input', tileId: 'bocw-tile', nameId: 'bocw-file-name' },
            { inputId: 'pmjay_input', tileId: 'pmjay-tile', nameId: 'pmjay-file-name' }
        ];

        tiles.forEach(function (item) {
            const input = document.getElementById(item.inputId);
            const tile = document.getElementById(item.tileId);
            const nameEl = document.getElementById(item.nameId);
            if (!input) return;

            input.addEventListener('change', function () {
                if (input.files && input.files[0]) {
                    const file = input.files[0];
                    if (file.size > 10 * 1024 * 1024) {
                        alert('दस्तावेज का आकार 10MB से अधिक नहीं होना चाहिए (File must be under 10MB)!');
                        input.value = '';
                        if (tile) tile.classList.remove('has-file');
                        if (nameEl) nameEl.style.display = 'none';
                        return;
                    }
                    if (tile) tile.classList.add('has-file');
                    if (nameEl) {
                        const sizeKb = (file.size / 1024).toFixed(1);
                        nameEl.innerText = '✓ ' + file.name + ' (' + sizeKb + ' KB)';
                        nameEl.style.display = 'inline-block';
                    }
                }
            });
        });
    }

    // 9. Smooth Non-Blocking AJAX Form Submission
    function initAjaxFormSubmission() {
        const form = document.getElementById('ayushman-form');
        const overlay = document.getElementById('ayushman-submit-overlay');
        const submitBtn = document.getElementById('btn-submit-main');
        const progressBar = document.getElementById('ayushman-submit-progress-bar');
        const statusText = document.getElementById('ayushman-submit-status');
        const elapsedText = document.getElementById('ayushman-submit-elapsed');
        const alertBox = document.getElementById('ayush-alert-container');
        let pendingPayment = null;

        if (!form) return;

        form.addEventListener('submit', function (e) {
            e.preventDefault();

            if (pendingPayment) {
                openPaymentCheckout(pendingPayment);
                return;
            }

            // Client-Side Validation
            const fullName = (document.getElementById('full_name') ? document.getElementById('full_name').value.trim() : '');
            const email = (document.getElementById('email') ? document.getElementById('email').value.trim() : '');
            const rawAadhaar = (document.getElementById('aadhaar_input') ? document.getElementById('aadhaar_input').value.replace(/\s+/g, '') : '');
            const mobile = (document.getElementById('mobile') ? document.getElementById('mobile').value.replace(/\D/g, '') : '');
            const consent = (document.getElementById('consent_accepted') ? document.getElementById('consent_accepted').checked : false);

            const validationErrors = [];
            if (!fullName) {
                validationErrors.push('कृपया मरीज / नागरिक का पूरा नाम दर्ज करें (Full Name is required).');
            }
            if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
                validationErrors.push('कृपया एक मान्य ईमेल आईडी दर्ज करें (Please enter a valid email address).');
            }
            if (rawAadhaar && !/^[2-9][0-9]{11}$/.test(rawAadhaar)) {
                validationErrors.push('आधार नंबर 12 अंकों का होना चाहिए और 2-9 से शुरू होना चाहिए (Valid 12-digit Aadhaar required).');
            }
            if (!/^[6-9][0-9]{9}$/.test(mobile)) {
                validationErrors.push('मोबाइल नंबर 10 अंकों का होना चाहिए और 6-9 से शुरू होना चाहिए (Valid 10-digit Mobile required).');
            }
            if (window.ayushmanVerifiedPhone !== mobile) {
                validationErrors.push('कृपया पहले OTP द्वारा अपना मोबाइल नंबर सत्यापित करें (Verify your mobile number with OTP first).');
            }
            if (!consent) {
                validationErrors.push('नियम, शर्तें एवं स्व-घोषणा सहमति स्वीकार करना अनिवार्य है (Terms & Consent must be accepted).');
            }

            if (validationErrors.length > 0) {
                displayFormErrors(validationErrors);
                return;
            }

            // Clear previous errors
            if (alertBox) {
                alertBox.innerHTML = '';
                alertBox.style.display = 'none';
            }

            // Lock submit button & show smooth progress overlay
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.innerHTML = '<i class="fas fa-circle-notch fa-spin me-2"></i> Saving application...';
            }

            const isHi = (document.documentElement.getAttribute('lang') === 'hi');
            if (overlay) overlay.style.display = 'flex';
            if (progressBar) progressBar.style.width = '20%';
            if (statusText) statusText.innerText = isHi ? 'विवरण अपलोड किया जा रहा है...' : 'Uploading details...';

            let seconds = 0;
            const timer = setInterval(function () {
                seconds++;
                if (elapsedText) elapsedText.innerText = seconds + 's';
            }, 1000);

            // Construct FormData for multipart upload
            const formData = new FormData(form);

            const xhr = new XMLHttpRequest();
            const apiUrl = form.getAttribute('action') || (window.BASE_URL ? window.BASE_URL + '/api/submit_ayushman.php' : 'api/submit_ayushman.php');

            xhr.open('POST', apiUrl, true);
            xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

            // Track real upload progress
            xhr.upload.onprogress = function (event) {
                if (event.lengthComputable) {
                    const percent = Math.min(85, Math.round((event.loaded / event.total) * 85));
                    if (progressBar) progressBar.style.width = Math.max(25, percent) + '%';
                    if (statusText) {
                        statusText.innerText = isHi ? 'अपलोडिंग: ' + percent + '% पूर्ण...' : 'Uploading: ' + percent + '%...';
                    }
                }
            };

            xhr.onload = function () {
                clearInterval(timer);

                let res = null;
                try {
                    res = JSON.parse(xhr.responseText);
                } catch (err) {
                    // Non-JSON response (e.g. fatal PHP error)
                    res = {
                        success: false,
                        message: 'सर्वर प्रतिक्रिया अमान्य है। कृपया पुनः प्रयास करें। (Server returned unexpected response)'
                    };
                }

                if (xhr.status >= 200 && xhr.status < 300 && res && res.success) {
                    if (res.is_existing && res.redirect_url) {
                        window.location.href = res.redirect_url;
                        return;
                    }

                    if (!res.checkout || !res.application_no) {
                        if (overlay) overlay.style.display = 'none';
                        if (submitBtn) {
                            submitBtn.disabled = false;
                            submitBtn.innerHTML = '<i class="fas fa-lock me-2"></i> Submit Application &amp; Pay ₹350';
                        }
                        displayFormErrors(['Payment details could not be loaded. Please try again.']);
                        return;
                    }

                    pendingPayment = {
                        applicationNo: res.application_no,
                        checkout: res.checkout,
                    };
                    if (progressBar) progressBar.style.width = '100%';
                    if (statusText) {
                        statusText.innerText = isHi ? 'अब ₹350 भुगतान पूरा करें...' : 'Continue to secure ₹350 payment...';
                    }
                    if (overlay) overlay.style.display = 'none';
                    if (submitBtn) {
                        submitBtn.disabled = false;
                        submitBtn.innerHTML = '<i class="fas fa-lock me-2"></i> Continue to ₹350 Payment';
                    }
                    displayPaymentReady();

                } else {
                    // Handle failure or validation errors smoothly without reload
                    if (overlay) overlay.style.display = 'none';
                    if (submitBtn) {
                        submitBtn.disabled = false;
                        submitBtn.innerHTML = '<i class="fas fa-lock me-2"></i> Submit Application &amp; Pay ₹350';
                    }

                    const errorList = (res && res.errors) ? res.errors : [(res && res.message ? res.message : 'सबमिशन विफल रहा। कृपया नेटवर्क जांचें और पुनः प्रयास करें।')];
                    displayFormErrors(errorList);
                }
            };

            xhr.onerror = function () {
                clearInterval(timer);
                if (overlay) overlay.style.display = 'none';
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = '<i class="fas fa-lock me-2"></i> Submit Application &amp; Pay ₹350';
                }
                displayFormErrors(['नेटवर्क त्रुटि: सर्वर से संपर्क नहीं हो सका। कृपया अपना इंटरनेट कनेक्शन जांचें। (Network connection failed)']);
            };

            xhr.send(formData);
        });

        function openPaymentCheckout(payment) {
            if (typeof window.Razorpay !== 'function') {
                displayFormErrors(['Secure payment checkout is unavailable. Check your connection, then click the payment button again.']);
                return;
            }

            let verificationStarted = false;
            const options = {
                key: payment.checkout.key,
                amount: payment.checkout.amount,
                currency: payment.checkout.currency,
                name: 'Ayushman Help Desk',
                description: 'Digital Health Smart ID facilitation fee',
                order_id: payment.checkout.order_id,
                prefill: {
                    name: payment.checkout.name,
                    email: payment.checkout.email,
                    contact: payment.checkout.mobile,
                },
                handler: function (response) {
                    verificationStarted = true;
                    const csrf = form.querySelector('input[name="csrf_token"]').value;
                    const body = new URLSearchParams({
                        application_no: payment.applicationNo,
                        razorpay_order_id: response.razorpay_order_id,
                        razorpay_payment_id: response.razorpay_payment_id,
                        razorpay_signature: response.razorpay_signature,
                        csrf_token: csrf,
                    });

                    const verifyUrl = new URL(
                        'verify_ayushman_payment.php',
                        form.getAttribute('action') || window.location.href
                    ).toString();
                    fetch(verifyUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
                        body: body.toString(),
                    })
                        .then(function (verifyResponse) {
                            return verifyResponse.json().then(function (result) {
                                if (!verifyResponse.ok || !result.success) {
                                    throw new Error(result.message || 'Payment verification failed.');
                                }
                                window.location.href = result.redirect_url;
                            });
                        })
                        .catch(function (error) {
                            displayFormErrors([error.message || 'Payment verification failed. Please retry.']);
                        });
                },
                modal: {
                    ondismiss: function () {
                        if (!verificationStarted) {
                            displayFormErrors(['Payment was not completed. Click “Continue to ₹350 Payment” to retry.']);
                        }
                    },
                },
                theme: { color: '#0b3c5d' },
            };

            try {
                const checkout = new window.Razorpay(options);
                checkout.on('payment.failed', function () {
                    displayFormErrors(['Payment failed. Please retry the ₹350 payment.']);
                });
                checkout.open();
            } catch (error) {
                displayFormErrors([error.message || 'Could not open secure payment checkout.']);
            }
        }

        function displayPaymentReady() {
            if (!alertBox) return;

            const isHi = (document.documentElement.getAttribute('lang') === 'hi');
            alertBox.innerHTML = '<div class="alert alert-info ayush-alert-errors" role="status">'
                + (isHi
                    ? 'आपका आवेदन सुरक्षित हो गया है। Razorpay भुगतान खोलने के लिए नीचे दिए गए भुगतान बटन पर क्लिक करें।'
                    : 'Your application is saved. Click the payment button below to open secure Razorpay checkout.')
                + '</div>';
            alertBox.style.display = 'block';
            if (submitBtn) submitBtn.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }

        function displayFormErrors(errors) {
            if (!alertBox) {
                alert(errors.join('\n'));
                return;
            }

            let html = '<div class="alert alert-danger ayush-alert-errors">';
            html += '<h5 style="margin: 0 0 8px; font-weight: 800;"><i class="fas fa-exclamation-triangle me-2"></i> कृपया निम्नलिखित त्रुटियों को सुधारें:</h5>';
            html += '<ul style="margin: 0; padding-left: 20px;">';
            errors.forEach(function (err) {
                html += '<li style="font-size: 0.9rem; margin-bottom: 4px;">' + escapeHtml(err) + '</li>';
            });
            html += '</ul></div>';

            alertBox.innerHTML = html;
            alertBox.style.display = 'block';
            alertBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }

        function escapeHtml(str) {
            const div = document.createElement('div');
            div.innerText = str;
            return div.innerHTML;
        }
    }

})();
