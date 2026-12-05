<?php
/**
 * healthcare-services.php
 * Hospital, Health Professional (HPR), Patient Telemedicine & School Health Services Hub
 * Connects citizens, doctors, hospitals, and schools directly to Rejuvenate Digital Health.
 */
require_once __DIR__ . '/config/config.php';

$portalBase = 'https://rejuvenatedigitalhealth.com';
$pageTitle = 'Hospital, Health Professional & Patient Services | ' . APP_NAME;
$metaDescription = 'Access HPR Health Professional registration & login, digital health card generation, online telemedicine booking, Hospital NABH standards, and Smart School Health Program via Rejuvenate Digital Health.';
$metaKeywords = 'HPR registration, doctor login, health professional portal, online telemedicine booking, hospital NABH accreditation, smart school health program, Rejuvenate Digital Health';
$canonicalUrl = BASE_URL . '/healthcare-services';
$activeNav = 'healthcare';

include __DIR__ . '/includes/header.php';
?>

<link rel="stylesheet" href="<?= BASE_URL ?>/css/healthcare-services.css?v=<?= @filemtime(__DIR__ . '/css/healthcare-services.css') ?: time() ?>">

<!-- Hero Section -->
<section class="hc-hero">
  <div class="container">
    <nav aria-label="breadcrumb">
      <ol class="breadcrumb detail-breadcrumb mb-3">
        <li class="breadcrumb-item"><a href="<?= BASE_URL ?>/index.php">Home</a></li>
        <li class="breadcrumb-item active" aria-current="page">Hospital &amp; Healthcare Services</li>
      </ol>
    </nav>

    <div class="hc-hero-grid">
      <div>
        <span class="hc-eyebrow">
          <i class="fas fa-hospital-user"></i>
          <span class="lang-text" data-en="CONNECTED DIGITAL HEALTHCARE GATEWAY" data-hi="एकीकृत डिजिटल हेल्थकेयर पोर्टल गेटवे">CONNECTED DIGITAL HEALTHCARE GATEWAY</span>
        </span>
        <h1 class="lang-text"
            data-en="Hospital, Health Professional, Patient &amp; School Health Services"
            data-hi="अस्पताल, स्वास्थ्य पेशेवर, रोगी एवं स्कूल स्वास्थ्य सेवाएं">
          Hospital, Health Professional, Patient &amp; School Health Services
        </h1>
        <p class="hc-hero-lead lang-text"
           data-en="Unified gateway connecting Healthcare Professionals (HPR), Patients (Online Telemedicine), NABH Hospitals, and Schools directly with our dedicated healthcare platform at Rejuvenate Digital Health."
           data-hi="हेल्थकेयर प्रोफेशनल्स (HPR), मरीजों (ऑनलाइन टेलीमेडिसिन), NABH अस्पतालों और स्कूलों को सीधे हमारे Rejuvenate Digital Health पोर्टल से जोड़ने वाला एकीकृत मंच।">
          Unified gateway connecting Healthcare Professionals (HPR), Patients (Online Telemedicine), NABH Hospitals, and Schools directly with our dedicated healthcare platform at Rejuvenate Digital Health.
        </p>
        <div class="hc-hero-cta-row">
          <a href="<?= $portalBase ?>/" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-primary">
            <i class="fas fa-external-link-alt"></i>
            <span class="lang-text" data-en="Visit Rejuvenate Digital Health Portal" data-hi="रीजूवेनेट डिजिटल हेल्थ पोर्टल खोलें">Visit Rejuvenate Digital Health Portal</span>
          </a>
          <a href="<?= BASE_URL ?>/ayushman-helpdesk.php" class="hc-btn hc-btn-success">
            <i class="fas fa-id-card"></i>
            <span class="lang-text" data-en="Ayushman Smart ID Desk" data-hi="आयुष्मान स्मार्ट आईडी डेस्क">Ayushman Smart ID Desk</span>
          </a>
        </div>
      </div>

      <!-- Connected Portal Card -->
      <aside class="hc-portal-card" aria-label="Connected Healthcare Platform">
        <div class="hc-portal-card-head">
          <div class="hc-portal-logo">
            <img src="<?= BASE_URL ?>/images/rejuvenate-logo.png" alt="Rejuvenate Digital Health" onerror="this.src='https://rejuvenatedigitalhealth.com/admin/uploads/logo/logo_header_691a7abe49524.png'">
          </div>
          <div>
            <div class="fw-bold text-dark" style="font-size: 0.95rem;">Rejuvenate Digital Health</div>
            <div class="text-muted" style="font-size: 0.76rem;">rejuvenatedigitalhealth.com</div>
          </div>
        </div>
        <div class="hc-portal-stats">
          <div class="hc-mini-stat">
            <strong>1. HPR &amp; Cards</strong>
            <span>Registration, Login &amp; ID</span>
          </div>
          <div class="hc-mini-stat">
            <strong>2. Telemedicine</strong>
            <span>Online Doctor Booking</span>
          </div>
          <div class="hc-mini-stat">
            <strong>3. Hospital NABH</strong>
            <span>Standards &amp; Onboarding</span>
          </div>
          <div class="hc-mini-stat">
            <strong>4. School Health</strong>
            <span>Smart Student Checkup</span>
          </div>
        </div>
        <a href="<?= $portalBase ?>/" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-outline w-100">
          <i class="fas fa-arrow-up-right-from-square"></i> Go to Official Healthcare Portal
        </a>
      </aside>
    </div>
  </div>
</section>

<!-- Quick Section Jump Bar -->
<nav class="hc-jump-bar" aria-label="Healthcare service sections">
  <div class="container">
    <div class="hc-jump-list">
      <a href="#section-health-professional" class="hc-jump-pill">
        <i class="fas fa-user-md text-primary"></i> 1. Health Professional (HPR)
      </a>
      <a href="#section-patient-services" class="hc-jump-pill">
        <i class="fas fa-laptop-medical text-success"></i> 2. Patient &amp; Telemedicine
      </a>
      <a href="#section-hospital-nabh" class="hc-jump-pill">
        <i class="fas fa-hospital text-warning"></i> 3. Hospital &amp; NABH
      </a>
      <a href="#section-school-health" class="hc-jump-pill">
        <i class="fas fa-school text-info"></i> 4. School Health Program
      </a>
    </div>
  </div>
</nav>

<main class="hc-main">
  <div class="container">

    <!-- =========================================================
         SECTION 1: HEALTH PROFESSIONAL SERVICES (HPR & CARD GEN)
         ========================================================= -->
    <section id="section-health-professional" class="hc-section" aria-labelledby="heading-hpr">
      <div class="hc-section-head">
        <div>
          <span class="hc-section-badge hc-badge-hpr">
            <i class="fas fa-stethoscope"></i> Section 01 &bull; Healthcare Professionals
          </span>
          <h2 id="heading-hpr" class="hc-section-title lang-text"
              data-en="Health Professional Services (HPR Registration, Login &amp; Card Generation)"
              data-hi="स्वास्थ्य पेशेवर सेवाएं (HPR पंजीकरण, लॉगिन एवं कार्ड जनरेशन)">
            Health Professional Services (HPR Registration, Login &amp; Card Generation)
          </h2>
          <p class="hc-section-desc lang-text"
             data-en="Dedicated digital onboarding for doctors, nurses, and healthcare specialists — HPR registration, secure clinician portal login, digital health card generation, and online clinic management."
             data-hi="डॉक्टरों, नर्सों और स्वास्थ्य विशेषज्ञों के लिए HPR पंजीकरण, डॉक्टर पोर्टल लॉगिन, डिजिटल हेल्थ कार्ड जनरेशन और ऑनलाइन क्लिनिक प्रबंधन सेवाएं।">
            Dedicated digital onboarding for doctors, nurses, and healthcare specialists — HPR registration, secure clinician portal login, digital health card generation, and online clinic management.
          </p>
        </div>
        <a href="<?= $portalBase ?>/doctor-network/" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-outline">
          <i class="fas fa-network-wired"></i> Doctor Network &rarr;
        </a>
      </div>

      <div class="hc-card-grid">
        <article class="hc-card">
          <div class="hc-card-top">
            <div class="hc-icon-box hc-icon-blue"><i class="fas fa-user-plus"></i></div>
            <h3>HPR Registration &amp; Doctor Signup</h3>
          </div>
          <p>Register as a verified healthcare professional under the ABDM Healthcare Professionals Registry (HPR) ecosystem and join the Rejuvenate Digital Health doctor panel.</p>
          <ul class="hc-card-list">
            <li>Doctor &amp; specialist onboarding</li>
            <li>Verified medical registration profile</li>
            <li>Digital clinic &amp; tele-consultation setup</li>
          </ul>
          <footer>
            <a href="<?= $portalBase ?>/doctor-signup/" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-primary">
              <i class="fas fa-external-link-alt"></i> HPR / Doctor Registration
            </a>
          </footer>
        </article>

        <article class="hc-card">
          <div class="hc-card-top">
            <div class="hc-icon-box hc-icon-teal"><i class="fas fa-right-to-bracket"></i></div>
            <h3>Health Professional Login</h3>
          </div>
          <p>Sign in to the Doctor &amp; Clinician Portal to manage patient appointments, video consultations, digital prescriptions, and clinical follow-ups.</p>
          <ul class="hc-card-list">
            <li>Manage OPD &amp; online consultations</li>
            <li>Review patient e-Medical Records (EMR)</li>
            <li>Issue verified digital prescriptions</li>
          </ul>
          <footer>
            <a href="<?= $portalBase ?>/doctor-login/" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-primary">
              <i class="fas fa-sign-in-alt"></i> Doctor Portal Login
            </a>
          </footer>
        </article>

        <article class="hc-card">
          <div class="hc-card-top">
            <div class="hc-icon-box hc-icon-green"><i class="fas fa-id-card-alt"></i></div>
            <h3>Digital Health Card Generation</h3>
          </div>
          <p>Generate ABHA Health IDs and Unified Digital Health Smart ID cards with encrypted QR verification for patients and healthcare beneficiaries.</p>
          <ul class="hc-card-list">
            <li>ABHA 14-digit Health ID creation</li>
            <li>Unified Ayushman Digital Smart Card</li>
            <li>Instant PVC print &amp; QR verification</li>
          </ul>
          <footer>
            <a href="<?= $portalBase ?>/user/my-abha.php" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-success">
              <i class="fas fa-external-link-alt"></i> ABHA Portal
            </a>
            <a href="<?= BASE_URL ?>/ayushman-helpdesk.php" class="hc-btn hc-btn-outline">
              <i class="fas fa-id-card"></i> Smart ID Desk
            </a>
          </footer>
        </article>

        <article class="hc-card">
          <div class="hc-card-top">
            <div class="hc-icon-box hc-icon-purple"><i class="fas fa-clinic-medical"></i></div>
            <h3>Online Clinic &amp; Specialist Directory</h3>
          </div>
          <p>Connect with multi-specialty online clinics, view active doctor profiles, and manage digital clinical schedules through Rejuvenate Digital Health.</p>
          <ul class="hc-card-list">
            <li>Multi-specialty department listing</li>
            <li>Public doctor profile showcase</li>
            <li>Direct patient booking integration</li>
          </ul>
          <footer>
            <a href="<?= $portalBase ?>/online-clinic/" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-outline">
              <i class="fas fa-external-link-alt"></i> Open Online Clinic
            </a>
          </footer>
        </article>
      </div>
    </section>

    <!-- =========================================================
         SECTION 2: PATIENT SERVICES (ONLINE TELEMEDICINE BOOKING)
         ========================================================= -->
    <section id="section-patient-services" class="hc-section" aria-labelledby="heading-patient">
      <div class="hc-section-head">
        <div>
          <span class="hc-section-badge hc-badge-patient">
            <i class="fas fa-hand-holding-heart"></i> Section 02 &bull; Patient Care
          </span>
          <h2 id="heading-patient" class="hc-section-title lang-text"
              data-en="Patient Services (Online Telemedicine Booking &amp; Digital Care)"
              data-hi="रोगी सेवाएं (ऑनलाइन टेलीमेडिसिन बुकिंग एवं डिजिटल स्वास्थ्य सेवा)">
            Patient Services (Online Telemedicine Booking &amp; Digital Care)
          </h2>
          <p class="hc-section-desc lang-text"
             data-en="Convenient online healthcare access for citizens and patients — book telemedicine doctor consultations, specialist appointments, diagnostic labs, e-EMR records, and emergency services."
             data-hi="नागरिकों और मरीजों के लिए घर बैठे ऑनलाइन टेलीमेडिसिन डॉक्टर परामर्श, अपॉइंटमेंट बुकिंग, लैब जांच, ई-मेडिकल रिकॉर्ड और एम्बुलेंस सेवाएं।">
            Convenient online healthcare access for citizens and patients — book telemedicine doctor consultations, specialist appointments, diagnostic labs, e-EMR records, and emergency services.
          </p>
        </div>
        <a href="<?= $portalBase ?>/online-services/tele-consultation-" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-success">
          <i class="fas fa-video"></i> Book Telemedicine &rarr;
        </a>
      </div>

      <div class="hc-card-grid">
        <article class="hc-card">
          <div class="hc-card-top">
            <div class="hc-icon-box hc-icon-green"><i class="fas fa-video"></i></div>
            <h3>Online Telemedicine Consultation</h3>
          </div>
          <p>Consult qualified specialist doctors online via telemedicine from anywhere, receive digital advice, and save travel time for routine &amp; follow-up care.</p>
          <ul class="hc-card-list">
            <li>Remote video &amp; tele-consultation</li>
            <li>Specialist doctors across 25+ fields</li>
            <li>Digital prescription &amp; follow-up support</li>
          </ul>
          <footer>
            <a href="<?= $portalBase ?>/online-services/tele-consultation-" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-success">
              <i class="fas fa-external-link-alt"></i> Book Tele-Consultation
            </a>
          </footer>
        </article>

        <article class="hc-card">
          <div class="hc-card-top">
            <div class="hc-icon-box hc-icon-blue"><i class="fas fa-calendar-check"></i></div>
            <h3>Online Doctor Appointment</h3>
          </div>
          <p>Schedule priority clinic or hospital appointments online by choosing your preferred medical department and doctor availability slot.</p>
          <ul class="hc-card-list">
            <li>Instant slot booking confirmation</li>
            <li>Department-wise specialist selection</li>
            <li>Reduced hospital waiting time</li>
          </ul>
          <footer>
            <a href="<?= $portalBase ?>/book-appointment/" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-primary">
              <i class="fas fa-external-link-alt"></i> Book Appointment
            </a>
          </footer>
        </article>

        <article class="hc-card">
          <div class="hc-card-top">
            <div class="hc-icon-box hc-icon-teal"><i class="fas fa-user-circle"></i></div>
            <h3>Patient Login &amp; e-Medical Records</h3>
          </div>
          <p>Access your personal patient account on Rejuvenate Digital Health to view booked appointments, lab reports, and longitudinal e-Medical Records (EMR).</p>
          <ul class="hc-card-list">
            <li>Centralized digital health records</li>
            <li>Secure patient sign-in &amp; registration</li>
            <li>Anytime access to prescriptions</li>
          </ul>
          <footer>
            <a href="<?= $portalBase ?>/user-login/" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-primary">
              <i class="fas fa-sign-in-alt"></i> Patient Login
            </a>
            <a href="<?= $portalBase ?>/signup.php" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-outline">
              Register
            </a>
          </footer>
        </article>

        <article class="hc-card">
          <div class="hc-card-top">
            <div class="hc-icon-box hc-icon-rose"><i class="fas fa-flask"></i></div>
            <h3>Diagnostics, e-Dispensary &amp; Ambulance</h3>
          </div>
          <p>Complete end-to-end patient support services directly on our connected healthcare portal — lab tests, online pharmacy, and emergency ambulance booking.</p>
          <ul class="hc-card-list">
            <li>Lab Investigation &amp; e-Diagnostics</li>
            <li>e-Dispensary medicine booking</li>
            <li>e-Emergency &amp; Ambulance support</li>
          </ul>
          <footer>
            <a href="<?= $portalBase ?>/online-services/book-your-lab-investigation" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-outline">
              Lab Booking
            </a>
            <a href="<?= $portalBase ?>/online-services/e-dispensary" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-outline">
              e-Dispensary
            </a>
            <a href="<?= $portalBase ?>/online-services/book-your-ambulance" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-outline">
              Ambulance
            </a>
          </footer>
        </article>
      </div>
    </section>

    <!-- =========================================================
         SECTION 3: HOSPITAL & NABH ACCREDITATION
         ========================================================= -->
    <section id="section-hospital-nabh" class="hc-section" aria-labelledby="heading-nabh">
      <div class="hc-section-head">
        <div>
          <span class="hc-section-badge hc-badge-nabh">
            <i class="fas fa-award"></i> Section 03 &bull; Hospital Quality &amp; Accreditation
          </span>
          <h2 id="heading-nabh" class="hc-section-title lang-text"
              data-en="Hospital &amp; NABH Accreditation Standards"
              data-hi="अस्पताल एवं NABH मान्यता मानक (गुणवत्ता व डिजिटल तैयारी)">
            Hospital &amp; NABH Accreditation Standards
          </h2>
          <p class="hc-section-desc lang-text"
             data-en="Comprehensive overview of NABH (National Accreditation Board for Hospitals &amp; Healthcare Providers) quality benchmarks and digital hospital connectivity on Rejuvenate Digital Health."
             data-hi="अस्पतालों के लिए NABH (राष्ट्रीय अस्पताल एवं स्वास्थ्य सेवा प्रदाता प्रत्यायन बोर्ड) गुणवत्ता मानकों की जानकारी और हमारे पोर्टल से अस्पताल कनेक्टिविटी।">
            Comprehensive overview of NABH (National Accreditation Board for Hospitals &amp; Healthcare Providers) quality benchmarks and digital hospital connectivity on Rejuvenate Digital Health.
          </p>
        </div>
        <a href="<?= $portalBase ?>/departments/" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-outline">
          <i class="fas fa-hospital-alt"></i> Clinical Departments &rarr;
        </a>
      </div>

      <!-- Informative NABH Overview Banner -->
      <div class="hc-nabh-banner">
        <div>
          <h3 class="fw-bold mb-2" style="font-size: 1.05rem; color: #92400e;">
            <i class="fas fa-shield-alt me-1"></i> What is NABH Accreditation &amp; Why It Matters for Hospitals?
          </h3>
          <p class="mb-0" style="font-size: 0.87rem; color: #475569; line-height: 1.58;">
            <strong>NABH (National Accreditation Board for Hospitals &amp; Healthcare Providers)</strong>, a constituent board of the Quality Council of India (QCI), establishes national benchmarks for patient safety, infection control, clinical governance, and standardized care delivery. NABH-compliant workflows improve patient trust and streamline <strong>Ayushman Bharat PM-JAY &amp; TPA insurance empanelment</strong>.
          </p>
        </div>
        <div class="hc-nabh-pills" aria-label="Key NABH focus areas">
          <span class="hc-nabh-pill"><i class="fas fa-check-circle me-1"></i> Patient Safety &amp; Rights</span>
          <span class="hc-nabh-pill"><i class="fas fa-check-circle me-1"></i> Infection Control (HIC)</span>
          <span class="hc-nabh-pill"><i class="fas fa-check-circle me-1"></i> Medication Management</span>
          <span class="hc-nabh-pill"><i class="fas fa-check-circle me-1"></i> Digital EMR &amp; Audit Trail</span>
          <span class="hc-nabh-pill"><i class="fas fa-check-circle me-1"></i> ABDM / HFR Integration</span>
          <span class="hc-nabh-pill"><i class="fas fa-check-circle me-1"></i> PM-JAY Empanelment Ready</span>
        </div>
      </div>

      <div class="hc-card-grid">
        <article class="hc-card">
          <div class="hc-card-top">
            <div class="hc-icon-box hc-icon-amber"><i class="fas fa-clipboard-check"></i></div>
            <h3>NABH Digital Records &amp; e-EMR Readiness</h3>
          </div>
          <p>Maintain structured electronic medical records (e-EMR), patient consent logs, and standardized clinical documentation aligned with NABH &amp; ABDM digital norms.</p>
          <ul class="hc-card-list">
            <li>Standardized OPD/IPD digital records</li>
            <li>Accurate clinical &amp; diagnostic history</li>
            <li>Faster audit &amp; compliance tracking</li>
          </ul>
          <footer>
            <a href="<?= $portalBase ?>/online-services/book-your-emr" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-primary">
              <i class="fas fa-external-link-alt"></i> Explore e-EMR Services
            </a>
          </footer>
        </article>

        <article class="hc-card">
          <div class="hc-card-top">
            <div class="hc-icon-box hc-icon-blue"><i class="fas fa-hospital-symbol"></i></div>
            <h3>Hospital Departments &amp; Specialist Network</h3>
          </div>
          <p>Browse multi-specialty clinical departments connected with Rejuvenate Digital Health — Cardiology, Orthopedics, General Medicine, Pediatrics, Radiology &amp; more.</p>
          <ul class="hc-card-list">
            <li>25+ clinical &amp; surgical specialties</li>
            <li>Integrated diagnostics &amp; tele-support</li>
            <li>Seamless referral coordination</li>
          </ul>
          <footer>
            <a href="<?= $portalBase ?>/departments/" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-outline">
              <i class="fas fa-external-link-alt"></i> View Departments
            </a>
          </footer>
        </article>

        <article class="hc-card">
          <div class="hc-card-top">
            <div class="hc-icon-box hc-icon-green"><i class="fas fa-handshake"></i></div>
            <h3>Hospital Onboarding &amp; NABH Support</h3>
          </div>
          <p>Connect your hospital or nursing home with Rejuvenate Digital Health for digital clinic integration, health card verification workflows, and NABH facilitation.</p>
          <ul class="hc-card-list">
            <li>Hospital &amp; clinic partnership desk</li>
            <li>Digital screening &amp; tele-ICU/OPD link</li>
            <li>Direct support on main portal</li>
          </ul>
          <footer>
            <a href="<?= $portalBase ?>/contact-us.php" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-success">
              <i class="fas fa-external-link-alt"></i> Connect Hospital Portal
            </a>
          </footer>
        </article>
      </div>
    </section>

    <!-- =========================================================
         SECTION 4: SCHOOL HEALTH PROGRAM
         ========================================================= -->
    <section id="section-school-health" class="hc-section" aria-labelledby="heading-school">
      <div class="hc-section-head">
        <div>
          <span class="hc-section-badge hc-badge-school">
            <i class="fas fa-graduation-cap"></i> Section 04 &bull; School Wellness Initiative
          </span>
          <h2 id="heading-school" class="hc-section-title lang-text"
              data-en="Smart School Health Program"
              data-hi="स्मार्ट स्कूल स्वास्थ्य कार्यक्रम (School Health Program)">
            Smart School Health Program
          </h2>
          <p class="hc-section-desc lang-text"
             data-en="Preventive student health checkups, growth &amp; vision screening, parent-consented digital health records, and dedicated school/student/teacher logins on Rejuvenate Digital Health."
             data-hi="छात्रों और शिक्षकों के लिए नियमित स्वास्थ्य जांच, ग्रोथ एवं विज़न स्क्रीनिंग, और डिजिटल हेल्थ रिकॉर्ड — सीधे Rejuvenate Digital Health पोर्टल पर।">
            Preventive student health checkups, growth &amp; vision screening, parent-consented digital health records, and dedicated school/student/teacher logins on Rejuvenate Digital Health.
          </p>
        </div>
        <a href="<?= $portalBase ?>/online-services/smart-school-health" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-primary">
          <i class="fas fa-external-link-alt"></i> Program Details &rarr;
        </a>
      </div>

      <div class="hc-card-grid">
        <article class="hc-card">
          <div class="hc-card-top">
            <div class="hc-icon-box hc-icon-purple"><i class="fas fa-child"></i></div>
            <h3>Smart School Health Checkup</h3>
          </div>
          <p>Structured school health camps covering general physical, dental, eye/vision, BMI growth tracking, and doctor-reviewed health screening reports.</p>
          <ul class="hc-card-list">
            <li>Annual preventive health screening</li>
            <li>Parent-consented digital health records</li>
            <li>Early detection &amp; specialist follow-up</li>
          </ul>
          <footer>
            <a href="<?= $portalBase ?>/online-services/smart-school-health" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-primary">
              <i class="fas fa-external-link-alt"></i> Open Smart School Health
            </a>
          </footer>
        </article>

        <article class="hc-card">
          <div class="hc-card-top">
            <div class="hc-icon-box hc-icon-blue"><i class="fas fa-school"></i></div>
            <h3>School Registration &amp; Login</h3>
          </div>
          <p>Register your school institution for the Smart School Health Program or sign in to the school coordinator portal to manage health checkup drives.</p>
          <ul class="hc-card-list">
            <li>Institution onboarding &amp; camp scheduling</li>
            <li>Batch student &amp; teacher tracking</li>
            <li>Compliant digital health dashboard</li>
          </ul>
          <footer>
            <a href="<?= $portalBase ?>/school-register.php" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-primary">
              <i class="fas fa-external-link-alt"></i> School Register
            </a>
            <a href="<?= $portalBase ?>/school-login.php" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-outline">
              School Login
            </a>
          </footer>
        </article>

        <article class="hc-card">
          <div class="hc-card-top">
            <div class="hc-icon-box hc-icon-teal"><i class="fas fa-user-graduate"></i></div>
            <h3>Student &amp; Teacher Portal Access</h3>
          </div>
          <p>Direct portal access for students, parents, and teachers to register and review digital school health checkup reports on Rejuvenate Digital Health.</p>
          <ul class="hc-card-list">
            <li>Student health profile &amp; reports</li>
            <li>Teacher wellness &amp; registration</li>
            <li>Hosted on Rejuvenate Digital Health</li>
          </ul>
          <footer>
            <a href="<?= $portalBase ?>/student-login.php" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-success">
              <i class="fas fa-external-link-alt"></i> Student Login
            </a>
            <a href="<?= $portalBase ?>/teacher-login.php" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-outline">
              Teacher Login
            </a>
          </footer>
        </article>
      </div>
    </section>

    <!-- Bottom Portal Redirect Banner -->
    <section class="hc-bridge-cta" aria-label="Rejuvenate Digital Health Portal Link">
      <div>
        <h2 class="lang-text"
            data-en="Ready to Access Full Healthcare Services on Rejuvenate Digital Health?"
            data-hi="रीजूवेनेट डिजिटल हेल्थ पोर्टल पर सभी स्वास्थ्य सेवाओं का लाभ उठाएं">
          Ready to Access Full Healthcare Services on Rejuvenate Digital Health?
        </h2>
        <p class="lang-text"
           data-en="Continue directly to our connected healthcare portal for HPR registration, online telemedicine booking, hospital NABH support, and school health programs."
           data-hi="HPR पंजीकरण, ऑनलाइन टेलीमेडिसिन बुकिंग, अस्पताल NABH सहायता और स्कूल स्वास्थ्य कार्यक्रम के लिए सीधे हमारे मुख्य पोर्टल पर जाएं।">
          Continue directly to our connected healthcare portal for HPR registration, online telemedicine booking, hospital NABH support, and school health programs.
        </p>
      </div>
      <a href="<?= $portalBase ?>/" target="_blank" rel="noopener noreferrer" class="hc-btn hc-btn-success" style="padding: 0.78rem 1.4rem; font-size: 0.94rem;">
        <i class="fas fa-arrow-up-right-from-square"></i> Open rejuvenatedigitalhealth.com
      </a>
    </section>

  </div>
</main>

<?php include __DIR__ . '/includes/footer.php'; ?>
