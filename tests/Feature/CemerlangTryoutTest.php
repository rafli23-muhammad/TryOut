<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Services\TryoutDataStore;

class CemerlangTryoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Reset store for idempotent testing
        TryoutDataStore::write(TryoutDataStore::defaultData());
    }

    public function test_landing_and_auth_pages_accessible()
    {
        $response = $this->get('/');
        $response->assertStatus(200);
        $response->assertSee('BIMBEL CEMERLANG');

        $response = $this->get('/login');
        $response->assertStatus(200);

        $response = $this->get('/register');
        $response->assertStatus(200);

        $response = $this->get('/admin/login');
        $response->assertStatus(200);
    }

    public function test_student_registration_and_login()
    {
        $testEmail = 'peserta_' . time() . '@test.com';
        $response = $this->post('/register', [
            'name' => 'Peserta Baru Cemerlang',
            'email' => $testEmail,
            'phone' => '081234567890',
            'school' => 'SMA Cemerlang 1',
            'password' => 'secret123',
        ]);
        $response->assertRedirect('/student/catalog');

        $response = $this->get('/logout');
        $response->assertRedirect('/');

        $response = $this->post('/login', [
            'email' => $testEmail,
            'password' => 'secret123',
        ]);
        $response->assertRedirect('/student/dashboard');

        // Test Edit Profile
        $response = $this->get('/student/profile');
        $response->assertStatus(200);
        $response->assertSee('Profil Siswa');

        $response = $this->post('/student/profile', [
            'name' => 'Peserta Update Cemerlang',
            'email' => $testEmail,
            'phone' => '089876543210',
            'school' => 'SMA Prestasi Jakarta',
            'password' => 'newpassword123',
        ]);
        $response->assertRedirect('/student/profile');
        $this->assertEquals('Peserta Update Cemerlang', session('student_name'));
        $this->assertEquals('SMA Prestasi Jakarta', session('student_school'));
    }

    public function test_admin_login_and_dashboard()
    {
        $response = $this->post('/admin/login', [
            'username' => 'admin',
            'password' => 'admin',
        ]);
        $response->assertRedirect('/admin/dashboard');

        $response = $this->withSession(['admin_id' => 'usr_admin', 'admin_username' => 'admin'])
            ->get('/admin/dashboard');
        $response->assertStatus(200);
        $response->assertSee('Ringkasan & Analitik Try Out');
    }

    public function test_packages_management_crud()
    {
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];

        // Create
        $response = $this->withSession($adminSession)->post('/admin/packages', [
            'title' => 'Simulasi UTBK Mandiri 2026',
            'category' => 'UTBK SNBT',
            'description' => 'Paket pengujian mandiri untuk siswa berprestasi',
            'duration_minutes' => 45,
            'passing_grade' => 65,
            'price' => 20000,
            'max_violations' => 3,
            'is_active' => '1',
        ]);
        $response->assertRedirect('/admin/packages');

        $data = TryoutDataStore::read();
        $created = collect($data['packages'])->firstWhere('title', 'Simulasi UTBK Mandiri 2026');
        $this->assertNotNull($created);

        // Update
        $response = $this->withSession($adminSession)->post('/admin/packages/' . $created['id'] . '/update', [
            'title' => 'Simulasi UTBK Mandiri 2026 (Updated)',
            'category' => 'UTBK SNBT',
            'description' => 'Updated deskripsi',
            'duration_minutes' => 50,
            'passing_grade' => 70,
            'price' => 25000,
            'max_violations' => 3,
            'is_active' => '1',
        ]);
        $response->assertRedirect('/admin/packages');

        // Delete
        $response = $this->withSession($adminSession)->post('/admin/packages/' . $created['id'] . '/delete');
        $response->assertRedirect('/admin/packages');
    }

    public function test_questions_crud_and_3_types()
    {
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];

        // 1. PG
        $response = $this->withSession($adminSession)->post('/admin/packages/pkg_utbk_2026/questions', [
            'type' => 'pg',
            'text' => 'Berapa hasil dari 5 + 5?',
            'option_a' => '8',
            'option_b' => '10',
            'option_c' => '12',
            'correct_pg' => 'B',
            'explanation' => '5 + 5 = 10 (Jawaban B).',
        ]);
        $response->assertRedirect('/admin/packages/pkg_utbk_2026/questions');

        // 2. MCMA
        $response = $this->withSession($adminSession)->post('/admin/packages/pkg_utbk_2026/questions', [
            'type' => 'mcma',
            'text' => 'Pilih bilangan genap:',
            'option_mcma_a' => '2',
            'option_mcma_b' => '4',
            'option_mcma_c' => '5',
            'correct_mcma' => ['A', 'B'],
            'explanation' => '2 dan 4 adalah bilangan genap.',
        ]);
        $response->assertRedirect('/admin/packages/pkg_utbk_2026/questions');

        // 3. TF
        $response = $this->withSession($adminSession)->post('/admin/packages/pkg_utbk_2026/questions', [
            'type' => 'tf',
            'text' => 'Bumi mengelilingi matahari.',
            'correct_tf' => 'Benar',
            'explanation' => 'Revolusi bumi mengelilingi matahari membutuhkan 365,25 hari.',
        ]);
        $response->assertRedirect('/admin/packages/pkg_utbk_2026/questions');
    }

    public function test_templates_download()
    {
        $response = $this->get('/admin/questions/template/csv');
        $response->assertStatus(200);

        $response = $this->get('/admin/questions/template/excel');
        $response->assertStatus(200);
    }

    public function test_checkout_and_payment_approval()
    {
        $studentSession = [
            'student_id' => 'usr_student_01',
            'student_name' => 'Budi Pratama Santoso',
            'student_email' => 'siswa@cemerlang.com',
        ];

        // Free package checkout -> auto approved
        $response = $this->withSession($studentSession)->post('/student/checkout/pkg_utbk_2026');
        $response->assertRedirect('/student/dashboard');

        // Paid package checkout -> pending
        $response = $this->withSession($studentSession)->post('/student/checkout/pkg_cpns_2026', [
            'payment_method' => 'Transfer Bank BCA',
        ]);
        $response->assertRedirect('/student/dashboard');

        $data = TryoutDataStore::read();
        $pendingOrder = collect($data['orders'])->first(fn($o) => $o['package_id'] === 'pkg_cpns_2026' && $o['status'] === 'pending');
        $this->assertNotNull($pendingOrder);

        // Admin approves payment
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];
        $response = $this->withSession($adminSession)->post('/admin/orders/' . $pendingOrder['id'] . '/approve');
        $response->assertRedirect();

        $data = TryoutDataStore::read();
        $approvedOrder = collect($data['orders'])->firstWhere('id', $pendingOrder['id']);
        $this->assertEquals('approved', $approvedOrder['status']);
    }

    public function test_exam_flow_snapshot_violation_and_evaluation()
    {
        $studentSession = [
            'student_id' => 'usr_student_01',
            'student_name' => 'Budi Pratama Santoso',
            'student_email' => 'siswa@cemerlang.com',
        ];

        // Camera check redirects directly to exam
        $response = $this->withSession($studentSession)->get('/student/camera-check/pkg_utbk_2026');
        $response->assertRedirect('/exam/pkg_utbk_2026');

        // Start exam
        $response = $this->withSession($studentSession)->get('/exam/pkg_utbk_2026');
        $response->assertStatus(200);
        $response->assertSee('Sisa Waktu');
        $safeQuestions = $response->viewData('safeQuestions');
        $this->assertNotEmpty($safeQuestions);
        $this->assertArrayHasKey('image', $safeQuestions[0]);

        $data = TryoutDataStore::read();
        $sess = end($data['exam_sessions']);
        $sessionId = $sess['id'];

        // Snapshot API
        $response = $this->withSession($studentSession)->post('/api/exam/' . $sessionId . '/snapshot', [
            'image' => 'data:image/jpeg;base64,mockImageFrame',
        ]);
        $response->assertJson(['success' => true]);

        // Violation API
        $response = $this->withSession($studentSession)->post('/api/exam/' . $sessionId . '/violation', [
            'violation_type' => 'tab_switch',
            'violation_message' => 'Pindah tab terdeteksi',
            'snapshot_image' => 'data:image/jpeg;base64,mockViolationFrame',
        ]);
        $response->assertJson(['success' => true]);

        // Save answer API
        $response = $this->withSession($studentSession)->post('/api/exam/' . $sessionId . '/save-answer', [
            'question_id' => 'q_utbk_01',
            'answer' => 'C',
            'is_doubt' => false,
        ]);
        $response->assertJson(['success' => true]);

        // Submit exam
        $response = $this->withSession($studentSession)->post('/exam/' . $sessionId . '/submit', [
            'answers' => [
                'q_utbk_01' => 'C',
                'q_utbk_03' => 'Benar',
            ]
        ]);
        $response->assertRedirect('/exam/' . $sessionId . '/result');

        // View result page with explanations
        $response = $this->withSession($studentSession)->get('/exam/' . $sessionId . '/result');
        $response->assertStatus(200);
        $response->assertSee('Hasil Evaluasi Instan');
        $response->assertSee('Pembahasan Singkat');
    }

    public function test_reports_and_exports()
    {
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];

        $response = $this->withSession($adminSession)->get('/admin/reports');
        $response->assertStatus(200);

        $response = $this->withSession($adminSession)->get('/admin/reports/export/csv');
        $response->assertStatus(200);

        $response = $this->withSession($adminSession)->get('/admin/reports/export/excel');
        $response->assertStatus(200);
    }

    public function test_payment_settings_management()
    {
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];

        // Access payment settings page
        $response = $this->withSession($adminSession)->get('/admin/payment-settings');
        $response->assertStatus(200);
        $response->assertSee('Kelola Rekening, E-Wallet & QRIS');

        // Update payment settings
        $response = $this->withSession($adminSession)->post('/admin/payment-settings', [
            'bank_name' => ['BCA Syariah', 'Bank Jago'],
            'account_number' => ['9900-1122', '1029-3847'],
            'account_holder' => ['Bimbel Cemerlang', 'Bendahara Bimbel'],
            'bank_active' => ['0' => '1', '1' => '1'],
            'ewallet_provider' => ['GoPay', 'ShopeePay'],
            'ewallet_phone' => ['0811-2233-4455', '0899-8877-6655'],
            'ewallet_holder' => ['Cemerlang Pay', 'Cemerlang Shopee'],
            'ewallet_active' => ['0' => '1', '1' => '1'],
            'qris_enabled' => '1',
            'qris_merchant_name' => 'BIMBEL CEMERLANG TEST QRIS',
            'qris_notes' => 'Scan QRIS untuk pembayaran langsung.',
            'instructions' => 'Instruksi pembayaran khusus.',
        ]);
        $response->assertRedirect('/admin/payment-settings');

        $data = TryoutDataStore::read();
        $this->assertEquals('BIMBEL CEMERLANG TEST QRIS', $data['payment_settings']['qris']['merchant_name']);
        $this->assertEquals('BCA Syariah', $data['payment_settings']['bank_accounts'][0]['bank_name']);
        $this->assertEquals('GoPay', $data['payment_settings']['ewallets'][0]['provider']);
    }

    public function test_pdf_question_generator_and_ai_refiner()
    {
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];

        // Access PDF generator page
        $response = $this->withSession($adminSession)->get('/admin/packages/pkg_utbk_2026/pdf');
        $response->assertStatus(200);
        $response->assertSee('Generate Soal');

        // Test AI Refine API
        $rawQuestion = [
            'number' => 1,
            'type' => 'pg',
            'text' => 'Garis direfleksikan terhadap y=-x, koordinat ujung-ujung garis adalah....',
            'options' => ['A' => '(-1, 6)', 'B' => '(2, -4)'],
            'correct_answer' => 'B',
            'explanation' => 'Rumus refleksi terhadap garis y=-x: (x, y) -> (-y, -x) => Bayangan: (2, -4).',
        ];

        $response = $this->withSession($adminSession)->postJson('/admin/packages/pkg_utbk_2026/pdf/ai-refine', [
            'questions' => [$rawQuestion],
        ]);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
        $json = $response->json();
        $this->assertNotEmpty($json['questions']);
        $this->assertStringContainsString('→', $json['questions'][0]['explanation']);

        // Test Saving PDF Questions with image
        $response = $this->withSession($adminSession)->post('/admin/packages/pkg_utbk_2026/pdf/save', [
            'questions' => [
                [
                    'text' => 'Soal dari ekstraksi PDF dengan gambar',
                    'type' => 'pg',
                    'option_a' => 'Opsi 1',
                    'option_b' => 'Opsi 2',
                    'correct_answer' => 'A',
                    'image' => '/uploads/questions/sample_diagram.png',
                    'explanation' => 'Pembahasan lengkap dan bersih.',
                ]
            ]
        ]);
        $response->assertRedirect('/admin/packages/pkg_utbk_2026/questions');

        $data = TryoutDataStore::read();
        $savedQ = collect($data['questions'])->last();
        $this->assertEquals('Soal dari ekstraksi PDF dengan gambar', $savedQ['text']);
        $this->assertEquals('/uploads/questions/sample_diagram.png', $savedQ['image']);
    }

    public function test_unified_smart_generator_and_word_extractor()
    {
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];

        // 1. Verify questions page has the unified Generate & Import Soal (AI) button and modal
        $response = $this->withSession($adminSession)->get('/admin/packages/pkg_utbk_2026/questions');
        $response->assertStatus(200);
        $response->assertSee('Generate & Import Soal (AI)', false);
        $response->assertSee('modal-smart-import');
        $response->assertSee('tab-btn-pdf');
        $response->assertSee('tab-btn-excel');
        $response->assertSee('tab-btn-word');

        // 2. Test Word (.docx) upload and extraction with AI refinement
        $docxPath = tempnam(sys_get_temp_dir(), 'test_docx_') . '.docx';
        $zip = new \ZipArchive();
        $zip->open($docxPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $xmlContent = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p><w:r><w:t>1. Nilai dari f(x) = 2x + 1 jika x = 3 adalah...</w:t></w:r></w:p>
    <w:p><w:r><w:t>A. 5</w:t></w:r></w:p>
    <w:p><w:r><w:t>B. 6</w:t></w:r></w:p>
    <w:p><w:r><w:t>C. 7</w:t></w:r></w:p>
    <w:p><w:r><w:t>D. 8</w:t></w:r></w:p>
    <w:p><w:r><w:t>Kunci: C</w:t></w:r></w:p>
    <w:p><w:r><w:t>Pembahasan: Substitusi nilai x: f(3) = 2(3) + 1 = 7.</w:t></w:r></w:p>
  </w:body>
</w:document>';
        $zip->addFromString('word/document.xml', $xmlContent);
        $zip->close();

        $uploadedDocx = new \Illuminate\Http\UploadedFile(
            $docxPath,
            'soal_matematika.docx',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            null,
            true
        );

        $response = $this->withSession($adminSession)->post('/admin/packages/pkg_utbk_2026/word/parse', [
            'word_file' => $uploadedDocx,
            'ai_refine' => '1',
        ]);
        $response->assertStatus(200);
        $response->assertSee('Tinjau & Verifikasi Soal (Word (.docx))', false);
        $response->assertSee('Nilai dari f(x) = 2x + 1');

        if (file_exists($docxPath)) {
            @unlink($docxPath);
        }
    }

    public function test_admin_user_management()
    {
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];

        // 1. View /admin/users list page
        $response = $this->withSession($adminSession)->get('/admin/users');
        $response->assertStatus(200);
        $response->assertSee('Kelola Akun & Pengguna');
        $response->assertSee('Daftar Akun Terdaftar');
        $response->assertSee('Tambah Akun Baru');

        // 2. Create a new student user
        $newUserData = [
            'name' => 'Budi Tester Gemastik',
            'email' => 'budi.tester@gemastik.id',
            'phone' => '081299988877',
            'role' => 'student',
            'school' => 'SMA Gemastik Indonesia',
            'password' => 'secret123',
        ];

        $response = $this->withSession($adminSession)->post('/admin/users', $newUserData);
        $response->assertRedirect('/admin/users');

        $data = TryoutDataStore::read();
        $createdUser = collect($data['users'])->firstWhere('email', 'budi.tester@gemastik.id');
        $this->assertNotNull($createdUser);
        $this->assertEquals('Budi Tester Gemastik', $createdUser['name']);
        $this->assertEquals('active', $createdUser['status']);
        $this->assertEquals('student', $createdUser['role']);
        $userId = $createdUser['id'];

        // Duplicate email validation check
        $duplicateResponse = $this->withSession($adminSession)->post('/admin/users', $newUserData);
        $duplicateResponse->assertSessionHas('error');

        // 3. Edit user profile
        $response = $this->withSession($adminSession)->post('/admin/users/' . $userId . '/update', [
            'name' => 'Budi Tester Gemastik Ed',
            'email' => 'budi.tester@gemastik.id',
            'phone' => '081299988877',
            'role' => 'student',
            'status' => 'active',
            'school' => 'SMA Unggulan Cemerlang',
        ]);
        $response->assertRedirect('/admin/users');

        $data = TryoutDataStore::read();
        $updatedUser = collect($data['users'])->firstWhere('id', $userId);
        $this->assertEquals('Budi Tester Gemastik Ed', $updatedUser['name']);
        $this->assertEquals('SMA Unggulan Cemerlang', $updatedUser['school']);

        // 4. Reset password
        $response = $this->withSession($adminSession)->post('/admin/users/' . $userId . '/reset-password', [
            'password' => 'newpassword999',
        ]);
        $response->assertRedirect();
        $data = TryoutDataStore::read();
        $pwdUser = collect($data['users'])->firstWhere('id', $userId);
        $this->assertEquals('newpassword999', $pwdUser['password']);

        // 5. Toggle status to suspended
        $response = $this->withSession($adminSession)->post('/admin/users/' . $userId . '/toggle-status');
        $response->assertRedirect();
        $data = TryoutDataStore::read();
        $suspendedUser = collect($data['users'])->firstWhere('id', $userId);
        $this->assertEquals('suspended', $suspendedUser['status']);

        // Suspended student cannot login
        $loginResponse = $this->post('/login', [
            'email' => 'budi.tester@gemastik.id',
            'password' => 'newpassword999',
        ]);
        $loginResponse->assertSessionHasErrors(['email']);

        // Toggle status back to active
        $response = $this->withSession($adminSession)->post('/admin/users/' . $userId . '/toggle-status');
        $response->assertRedirect();
        $data = TryoutDataStore::read();
        $activeUser = collect($data['users'])->firstWhere('id', $userId);
        $this->assertEquals('active', $activeUser['status']);

        // 6. Admin self-protection
        $selfToggle = $this->withSession($adminSession)->post('/admin/users/usr_admin/toggle-status');
        $selfToggle->assertSessionHas('error');

        $selfDelete = $this->withSession($adminSession)->post('/admin/users/usr_admin/delete');
        $selfDelete->assertSessionHas('error');

        // 7. Delete user
        $response = $this->withSession($adminSession)->post('/admin/users/' . $userId . '/delete');
        $response->assertRedirect('/admin/users');

        $data = TryoutDataStore::read();
        $deletedCheck = collect($data['users'])->firstWhere('id', $userId);
        $this->assertNull($deletedCheck);
    }

    public function test_admin_can_update_profile_gmail_and_password()
    {
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];

        // 1. Visit admin profile page
        $response = $this->withSession($adminSession)->get('/admin/profile');
        $response->assertStatus(200);
        $response->assertSee('Profil & Akun Administrator');
        $response->assertSee('Akun Email / Gmail');
        $response->assertSee('Kata Sandi Baru');

        // 2. Update Gmail and Password
        $response = $this->withSession($adminSession)->post('/admin/profile', [
            'name' => 'Super Admin Cemerlang',
            'username' => 'admincemerlang',
            'email' => 'admin.cemerlang@gmail.com',
            'phone' => '081299887766',
            'current_password' => 'admin',
            'new_password' => 'passwordbaru2026',
            'new_password_confirmation' => 'passwordbaru2026',
        ]);
        $response->assertRedirect('/admin/profile');
        $response->assertSessionHas('success');

        // Verify data store has been updated
        $data = TryoutDataStore::read();
        $admin = collect($data['users'])->firstWhere('id', 'usr_admin');
        $this->assertEquals('admin.cemerlang@gmail.com', $admin['email']);
        $this->assertEquals('admincemerlang', $admin['username']);
        $this->assertEquals('passwordbaru2026', $admin['password']);

        // 3. Test logging in using the new Gmail address and new password
        $loginResponse = $this->post('/admin/login', [
            'username' => 'admin.cemerlang@gmail.com',
            'password' => 'passwordbaru2026',
        ]);
        $loginResponse->assertRedirect('/admin/dashboard');

        // 4. Restore original admin credentials for clean test state
        $this->withSession(['admin_id' => 'usr_admin', 'admin_username' => 'admincemerlang'])->post('/admin/profile', [
            'name' => 'Administrator Bimbel Cemerlang',
            'username' => 'admin',
            'email' => 'admin@cemerlang.com',
            'phone' => '081299998888',
            'current_password' => 'passwordbaru2026',
            'new_password' => 'admin',
            'new_password_confirmation' => 'admin',
        ]);
    }

    public function test_google_auth_registration_and_login()
    {
        // 1. Test registration via simulated Google device one tap
        $response = $this->postJson('/auth/google/callback', [
            'credential' => 'demo_google_one_tap',
        ]);
        $response->assertStatus(200);
        $response->assertJsonStructure(['success', 'message', 'redirect_url']);
        $response->assertSessionHas('student_id');
        $response->assertSessionHas('student_email', 'siswa.google@gmail.com');

        // 2. Test registration via simulated Google JWT ID token
        $header = rtrim(strtr(base64_encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])), '+/', '-_'), '=');
        $payload = rtrim(strtr(base64_encode(json_encode([
            'sub' => 'google_sub_testing_12345',
            'email' => 'siswa.baru.google@cemerlang.test',
            'name' => 'Siswa Baru Google',
            'picture' => 'https://lh3.googleusercontent.com/test_avatar.png',
        ])), '+/', '-_'), '=');
        $jwtToken = $header . '.' . $payload . '.dummy_signature_for_test';

        $jwtResponse = $this->postJson('/auth/google/callback', [
            'credential' => $jwtToken,
        ]);
        $jwtResponse->assertStatus(200);
        $jwtResponse->assertJson(['success' => true]);
        $jwtResponse->assertSessionHas('student_email', 'siswa.baru.google@cemerlang.test');

        // 3. Verify student created in data store with Google ID and avatar
        $data = TryoutDataStore::read();
        $student = collect($data['users'])->firstWhere('email', 'siswa.baru.google@cemerlang.test');
        $this->assertNotNull($student);
        $this->assertEquals('google_sub_testing_12345', $student['google_id']);
        $this->assertEquals('https://lh3.googleusercontent.com/test_avatar.png', $student['avatar']);

        // 4. Test re-login for the same user via Google
        $loginResponse = $this->postJson('/auth/google/callback', [
            'credential' => $jwtToken,
        ]);
        $loginResponse->assertStatus(200);
        $loginResponse->assertJson(['success' => true]);
        $this->assertStringContainsString('dashboard', $loginResponse->json('redirect_url'));
    }

    public function test_facebook_auth_registration_and_login()
    {
        // 1. Test redirect to Facebook OAuth
        $response = $this->get('/auth/facebook/redirect');
        $response->assertStatus(302);
        $this->assertStringContainsString('facebook.com', $response->headers->get('Location'));

        // 2. Test registration via simulated Facebook callback
        $callbackResponse = $this->postJson('/auth/facebook/callback', [
            'credential' => 'demo_facebook',
        ]);
        $callbackResponse->assertStatus(200);
        $callbackResponse->assertJsonStructure(['success', 'message', 'redirect_url']);
        $callbackResponse->assertSessionHas('student_id');
        $callbackResponse->assertSessionHas('student_email', 'siswa.facebook@gmail.com');

        // 3. Verify user in data store has facebook_id
        $data = TryoutDataStore::read();
        $student = collect($data['users'])->firstWhere('email', 'siswa.facebook@gmail.com');
        $this->assertNotNull($student);
        $this->assertNotEmpty($student['facebook_id']);
        $this->assertStringContainsString('fb_demo_', $student['facebook_id']);

        // 4. Test re-login for the same student
        $loginResponse = $this->postJson('/auth/facebook/callback', [
            'credential' => 'demo_facebook',
        ]);
        $loginResponse->assertStatus(200);
        $loginResponse->assertJson(['success' => true]);
        $this->assertStringContainsString('dashboard', $loginResponse->json('redirect_url'));
    }

    public function test_irt_scoring_service_and_evaluation()
    {
        $package = [
            'id' => 'pkg_snbt_test',
            'title' => 'Simulasi SNBT IRT',
            'category' => 'SNBT',
            'passing_grade' => 650,
        ];

        $questions = [
            [
                'id' => 'q1',
                'type' => 'pg',
                'correct_answer' => 'A',
                'difficulty' => 'mudah',
            ],
            [
                'id' => 'q2',
                'type' => 'pg',
                'correct_answer' => 'B',
                'difficulty' => 'sedang',
            ],
            [
                'id' => 'q3',
                'type' => 'pg',
                'correct_answer' => 'C',
                'difficulty' => 'sukar',
            ],
        ];

        // 1. All correct: score 1000
        $allCorrect = \App\Services\IrtScoringService::evaluateExam($package, $questions, ['q1' => 'A', 'q2' => 'B', 'q3' => 'C']);
        $this->assertEquals(1000.0, $allCorrect['score']);
        $this->assertEquals(1000.0, $allCorrect['irt_score']);
        $this->assertTrue($allCorrect['is_passed']);
        $this->assertEquals(3, $allCorrect['correct_count']);

        // 2. All wrong: score 200
        $allWrong = \App\Services\IrtScoringService::evaluateExam($package, $questions, ['q1' => 'D', 'q2' => 'D', 'q3' => 'D']);
        $this->assertEquals(200.0, $allWrong['score']);
        $this->assertFalse($allWrong['is_passed']);
        $this->assertEquals(0, $allWrong['correct_count']);

        // 3. Answering only hard question yields higher score than only easy question
        $onlyHard = \App\Services\IrtScoringService::evaluateExam($package, $questions, ['q3' => 'C']);
        $onlyEasy = \App\Services\IrtScoringService::evaluateExam($package, $questions, ['q1' => 'A']);
        $this->assertGreaterThan($onlyEasy['score'], $onlyHard['score']);

        // 4. Test Matrix TF (Tabel Pernyataan Benar/Salah)
        $matrixQuestion = [
            'id' => 'q_matrix',
            'type' => 'matrix_tf',
            'statements' => [
                'Pernyataan 1',
                'Pernyataan 2',
                'Pernyataan 3',
            ],
            'correct_answer' => [
                '0' => 'Salah',
                '1' => 'Benar',
                '2' => 'Benar',
            ],
            'difficulty' => 'sedang',
        ];

        $matrixPass = \App\Services\IrtScoringService::evaluateExam($package, [$matrixQuestion], [
            'q_matrix' => ['0' => 'Salah', '1' => 'Benar', '2' => 'Benar'],
        ]);
        $this->assertEquals(1000.0, $matrixPass['score']);
        $this->assertTrue($matrixPass['is_passed']);

        $matrixFail = \App\Services\IrtScoringService::evaluateExam($package, [$matrixQuestion], [
            'q_matrix' => ['0' => 'Benar', '1' => 'Benar', '2' => 'Benar'],
        ]);
        $this->assertEquals(200.0, $matrixFail['score']);
    }

    public function test_admin_can_manage_bimbel_tokens()
    {
        // 1. Admin login session
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];

        // 2. View tokens index
        $res = $this->withSession($adminSession)->get('/admin/tokens');
        $res->assertStatus(200);
        $res->assertSee('Kelola Token Siswa Bimbel');

        // 3. Create a token
        $tokenCode = 'BIMBEL-TEST-2026';
        $res = $this->withSession($adminSession)->post('/admin/tokens', [
            'code' => $tokenCode,
            'max_uses' => 10,
            'expires_at' => date('Y-m-d', strtotime('+30 days')),
            'notes' => 'Token Kelas 12 Intensif UTBK',
        ]);
        $res->assertRedirect('/admin/tokens');
        $res->assertSessionHas('success');

        // Verify in store
        $store = TryoutDataStore::read();
        $token = collect($store['bimbel_tokens'] ?? [])->firstWhere('code', $tokenCode);
        $this->assertNotNull($token);
        $this->assertEquals(10, $token['max_uses']);
        $this->assertTrue($token['is_active']);

        // 4. Toggle token status
        $res = $this->withSession($adminSession)->post('/admin/tokens/' . $token['id'] . '/toggle');
        $res->assertRedirect('/admin/tokens');
        $store = TryoutDataStore::read();
        $token = collect($store['bimbel_tokens'] ?? [])->firstWhere('id', $token['id']);
        $this->assertFalse($token['is_active']);

        // Toggle back to active
        $this->withSession($adminSession)->post('/admin/tokens/' . $token['id'] . '/toggle');

        // 5. Delete token
        $res = $this->withSession($adminSession)->post('/admin/tokens/' . $token['id'] . '/delete');
        $res->assertRedirect('/admin/tokens');
        $store = TryoutDataStore::read();
        $this->assertNull(collect($store['bimbel_tokens'] ?? [])->firstWhere('id', $token['id']));
    }

    public function test_student_registration_with_bimbel_token_grants_instant_free_access()
    {
        // Setup a token first
        \App\Services\BimbelTokenService::createToken([
            'code' => 'BIMBEL-REG-FREE',
            'max_uses' => 5,
            'notes' => 'Registration Token',
        ]);

        $testEmail = 'bimbel_student_' . time() . '@test.com';
        $res = $this->post('/register', [
            'name' => 'Siswa Bimbel Pendaftar',
            'email' => $testEmail,
            'phone' => '0899998888',
            'school' => 'SMA Bimbel 1',
            'password' => 'secret123',
            'bimbel_token' => 'BIMBEL-REG-FREE',
        ]);
        $res->assertRedirect('/student/dashboard');
        $res->assertSessionHas('success');

        // Verify student type in store is bimbel
        $store = TryoutDataStore::read();
        $user = collect($store['users'])->firstWhere('email', $testEmail);
        $this->assertNotNull($user);
        $this->assertEquals('bimbel', $user['student_type'] ?? null);

        // Verify user has auto-approved orders for all packages
        $packages = $store['packages'] ?? [];
        $orders = collect($store['orders'])->where('student_id', $user['id']);
        $this->assertCount(count($packages), $orders);
        foreach ($orders as $order) {
            $this->assertEquals('approved', $order['status']);
            $this->assertEquals(0, $order['amount']);
        }

        // Verify token used count incremented
        $token = collect($store['bimbel_tokens'] ?? [])->firstWhere('code', 'BIMBEL-REG-FREE');
        $this->assertEquals(1, $token['used_count']);
        $this->assertCount(1, $token['claimed_users']);
    }

    public function test_student_can_claim_bimbel_token_from_profile()
    {
        // 1. Create a token
        \App\Services\BimbelTokenService::createToken([
            'code' => 'BIMBEL-UPGRADE',
            'max_uses' => 5,
        ]);

        // 2. Register as regular student without token
        $email = 'reguler_' . time() . '@test.com';
        $this->post('/register', [
            'name' => 'Siswa Reguler Awal',
            'email' => $email,
            'phone' => '0877776666',
            'school' => 'SMA Reguler',
            'password' => 'secret123',
        ]);

        $store = TryoutDataStore::read();
        $user = collect($store['users'])->firstWhere('email', $email);
        $this->assertEquals('umum', $user['student_type'] ?? 'umum');

        // 3. Login as this student
        $studentSession = [
            'student_id' => $user['id'],
            'student_name' => $user['name'],
            'student_email' => $user['email'],
            'student_type' => 'umum',
        ];

        // 4. Claim token
        $res = $this->from('/student/profile')->withSession($studentSession)->post('/student/claim-token', [
            'bimbel_token' => 'BIMBEL-UPGRADE',
        ]);
        $res->assertRedirect('/student/profile');
        $res->assertSessionHas('success');

        // Check updated status
        $this->assertTrue(\App\Services\BimbelTokenService::isBimbelStudent($user['id']));

        // Attempting to claim again should warn already claimed
        $resAgain = $this->from('/student/profile')->withSession($studentSession)->post('/student/claim-token', [
            'bimbel_token' => 'BIMBEL-UPGRADE',
        ]);
        $resAgain->assertSessionHas('warning');
    }

    public function test_bimbel_student_can_start_exam_directly_without_manual_order()
    {
        // 1. Setup bimbel student
        $store = TryoutDataStore::read();
        $packages = $store['packages'] ?? [];
        $firstPackage = $packages[0];

        $studentId = 'usr_bimbel_direct_' . time();
        $store['users'][] = [
            'id' => $studentId,
            'name' => 'Siswa Bimbel Langsung Ujian',
            'email' => 'bimbel_direct@test.com',
            'role' => 'user',
            'student_type' => 'bimbel',
            'created_at' => date('Y-m-d H:i:s'),
        ];
        TryoutDataStore::write($store);

        // 2. Start exam directly as bimbel student
        $res = $this->withSession([
            'student_id' => $studentId,
            'student_name' => 'Siswa Bimbel Langsung Ujian',
            'student_email' => 'bimbel_direct@test.com',
            'student_type' => 'bimbel',
        ])->get('/exam/' . $firstPackage['id']);

        $res->assertStatus(200);
        $res->assertSee('Sisa Waktu');
    }

    public function test_snbt_and_tka_sd_smp_sma_categories_separated()
    {
        $studentSession = [
            'student_id' => 'usr_student_01',
            'student_name' => 'Budi Pratama Santoso',
            'student_email' => 'siswa@cemerlang.com',
        ];

        $res = $this->withSession($studentSession)->get('/student/catalog');
        $res->assertStatus(200);
        $res->assertSee('UTBK - SNBT');
        $res->assertSee('TKA SD');
        $res->assertSee('TKA SMP');
        $res->assertSee('TKA SMA');

        // Admin creates a dedicated TKA SMP package with max 2 attempts
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];
        $createRes = $this->withSession($adminSession)->post('/admin/packages', [
            'title' => 'Latihan TKA SMP Khusus',
            'category' => 'TKA SMP',
            'description' => 'Paket TKA SMP',
            'duration_minutes' => 45,
            'passing_grade' => 650,
            'price' => 0,
            'max_violations' => 3,
            'max_attempts' => 2,
            'is_active' => '1',
        ]);
        $createRes->assertRedirect('/admin/packages');

        $data = TryoutDataStore::read();
        $created = collect($data['packages'])->firstWhere('title', 'Latihan TKA SMP Khusus');
        $this->assertNotNull($created);
        $this->assertEquals('TKA SMP', $created['category']);
        $this->assertEquals(2, $created['max_attempts']);
    }

    public function test_max_two_attempts_per_package_and_answer_key_anti_screenshot_and_charts()
    {
        $studentSession = [
            'student_id' => 'usr_student_01',
            'student_name' => 'Budi Pratama Santoso',
            'student_email' => 'siswa@cemerlang.com',
        ];

        // Attempt 1 on pkg_utbk_2026
        $start1 = $this->withSession($studentSession)->get('/exam/pkg_utbk_2026');
        $start1->assertStatus(200);
        $start1->assertSee('anti-ss-watermark-grid');
        $start1->assertSee('getDisplayMedia');

        $data = TryoutDataStore::read();
        $session1 = end($data['exam_sessions']);
        $this->assertEquals(1, $session1['attempt_number']);

        $submit1 = $this->withSession($studentSession)->post('/exam/' . $session1['id'] . '/submit', [
            'answers' => ['q_utbk_01' => 'C'],
        ]);
        $submit1->assertRedirect('/exam/' . $session1['id'] . '/result');

        // Attempt 2 on pkg_utbk_2026
        $start2 = $this->withSession($studentSession)->get('/exam/pkg_utbk_2026');
        $start2->assertStatus(200);

        $data = TryoutDataStore::read();
        $session2 = end($data['exam_sessions']);
        $this->assertNotEquals($session1['id'], $session2['id']);
        $this->assertEquals(2, $session2['attempt_number']);

        $submit2 = $this->withSession($studentSession)->post('/exam/' . $session2['id'] . '/submit', [
            'answers' => ['q_utbk_01' => 'C', 'q_utbk_03' => 'Benar'],
        ]);
        $submit2->assertRedirect('/exam/' . $session2['id'] . '/result');

        // Attempt 3 MUST be blocked (max 2 attempts reached)
        $start3 = $this->withSession($studentSession)->get('/exam/pkg_utbk_2026');
        $start3->assertRedirect('/student/dashboard');
        $start3->assertSessionHas('warning');

        // Student STILL can view answer keys, explanations, anti-screenshot shield & charts on result page
        $resultRes = $this->withSession($studentSession)->get('/exam/' . $session2['id'] . '/result');
        $resultRes->assertStatus(200);
        $resultRes->assertSee('Kunci Jawaban');
        $resultRes->assertSee('Anti-Screenshot Aktif');
        $resultRes->assertSee('readonly-ss-curtain');
        $resultRes->assertSee('resultAnswerDoughnutChart');
        $resultRes->assertSee('resultAttemptCompareChart');

        // Student dashboard displays limit status & score progression charts
        $dashRes = $this->withSession($studentSession)->get('/student/dashboard');
        $dashRes->assertStatus(200);
        $dashRes->assertSee('Kesempatan: 2/2');
        $dashRes->assertSee('studentScoreTrendChart');
        $dashRes->assertSee('studentCategoryBestChart');

        // Admin dashboard & reports display score analytics charts
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];
        $adminDash = $this->withSession($adminSession)->get('/admin/dashboard');
        $adminDash->assertStatus(200);
        $adminDash->assertSee('adminDashboardCategoryChart');

        $adminRep = $this->withSession($adminSession)->get('/admin/reports');
        $adminRep->assertStatus(200);
        $adminRep->assertSee('adminReportDistributionChart');
        $adminRep->assertSee('adminReportPassDoughnutChart');
    }

    public function test_exam_answers_saved_even_when_form_submits_empty_array_and_initializes_js_object()
    {
        $studentSession = [
            'student_id' => 'usr_student_01',
            'student_name' => 'Budi Pratama Santoso',
            'student_email' => 'siswa@cemerlang.com',
        ];

        $start = $this->withSession($studentSession)->get('/exam/pkg_utbk_2026');
        $start->assertStatus(200);
        // Must initialize saved answers as JSON object {}, never JS array []
        $start->assertSee('const rawSavedAnswers = {};', false);

        $data = TryoutDataStore::read();
        $session = end($data['exam_sessions']);

        // Save answer via real-time API
        $this->withSession($studentSession)->postJson('/api/exam/' . $session['id'] . '/save-answer', [
            'question_id' => 'q_utbk_01',
            'answer' => 'C',
            'is_doubt' => false,
        ])->assertJson(['success' => true]);

        // Submit with empty '[]' string (simulating blocked screen or race)
        $submit = $this->withSession($studentSession)->post('/exam/' . $session['id'] . '/submit', [
            'answers' => '[]',
        ]);
        $submit->assertRedirect('/exam/' . $session['id'] . '/result');

        $result = $this->withSession($studentSession)->get('/exam/' . $session['id'] . '/result');
        $result->assertStatus(200);
        $result->assertSee('Benar (+');
        $result->assertSee('Poin IRT)');
    }

    public function test_pdf_parser_handles_inline_options_flexible_prefixes_and_trailing_keys()
    {
        $rawText = "1. Berapakah hasil 12 x 2?\n"
            . "A. 12   B. 24   C. 36   D. 48\n"
            . "No. 2. Ibu kota Provinsi Jawa Tengah adalah...\n"
            . "a. Solo   b. Semarang   c. Yogyakarta   d. Malang\n"
            . "KUNCI JAWABAN\n"
            . "1. B\n"
            . "2. B\n";

        $refMethod = new \ReflectionMethod(\App\Services\PdfQuestionExtractor::class, 'parseQuestionsStream');
        $refMethod->setAccessible(true);
        $parsed = $refMethod->invoke(null, $rawText, 'pkg_utbk_2026');

        $this->assertCount(2, $parsed);
        $this->assertEquals('Berapakah hasil 12 x 2?', $parsed[0]['text']);
        $this->assertEquals('24', $parsed[0]['options']['B']);
        $this->assertEquals('48', $parsed[0]['options']['D']);
        $this->assertEquals('B', $parsed[0]['correct_answer']);

        $this->assertEquals('Ibu kota Provinsi Jawa Tengah adalah...', $parsed[1]['text']);
        $this->assertEquals('Semarang', $parsed[1]['options']['B']);
        $this->assertEquals('B', $parsed[1]['correct_answer']);
    }

    public function test_admin_can_configure_gemini_ai_key_and_parse_scanned_pdf_with_ai()
    {
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];

        // 1. Save Gemini API Key
        $res = $this->withSession($adminSession)->post('/admin/ai-settings', [
            'gemini_api_key' => 'AIzaTestMockKey12345',
        ]);
        $res->assertSessionHas('success');
        $this->assertTrue(\App\Services\AiQuestionService::hasApiKey());

        // 2. Fake Gemini API response for an image/scanned PDF with zero text layer
        \Illuminate\Support\Facades\Http::fake([
            'generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                [
                                    'text' => json_encode([
                                        'questions' => [
                                            [
                                                'number' => 1,
                                                'type' => 'pg',
                                                'text' => 'Hasil integral dari 2x dx adalah...',
                                                'options' => [
                                                    'A' => 'x + C',
                                                    'B' => 'x^2 + C',
                                                    'C' => '2x^2 + C',
                                                    'D' => '2 + C',
                                                ],
                                                'correct_answer' => 'B',
                                                'explanation' => 'Integral x^n dx = x^(n+1)/(n+1), maka ∫ 2x dx = x^2 + C.',
                                            ],
                                        ],
                                    ]),
                                ],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        // Minimal dummy PDF header (no extractable text)
        $pdfPath = tempnam(sys_get_temp_dir(), 'scan_pdf_') . '.pdf';
        file_put_contents($pdfPath, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF");

        $uploadedPdf = new \Illuminate\Http\UploadedFile(
            $pdfPath,
            'soal_scan.pdf',
            'application/pdf',
            null,
            true
        );

        $parseRes = $this->withSession($adminSession)->post('/admin/packages/pkg_utbk_2026/pdf/parse', [
            'pdf_file' => $uploadedPdf,
            'use_ai_pdf' => '1',
            'ai_refine' => '1',
        ]);

        $parseRes->assertStatus(200);
        $parseRes->assertSee('PDF via AI Gemini');
        $parseRes->assertSee('Hasil integral dari 2x dx adalah...');
        $parseRes->assertSee('x^2 + C');

        @unlink($pdfPath);
    }

    public function test_word_and_excel_ai_extraction_and_semicolon_csv_import()
    {
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];
        \App\Services\AiQuestionService::saveApiKey('AIzaMockKeyForWordExcel');

        // 1. Word (.docx) with Office Math <m:t> and no standard numbering parsed by AI
        \Illuminate\Support\Facades\Http::fake([
            'generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'questions' => [[
                                    'number' => 1,
                                    'type' => 'pg',
                                    'text' => 'Turunan dari f(x) = x^3 adalah...',
                                    'options' => ['A' => 'x^2', 'B' => '3x^2', 'C' => '3x', 'D' => 'x^3'],
                                    'correct_answer' => 'B',
                                    'explanation' => 'Turunan x^n adalah n*x^(n-1), jadi 3x^2.',
                                ]],
                            ]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $docxPath = tempnam(sys_get_temp_dir(), 'word_math_') . '.docx';
        $zip = new \ZipArchive();
        $zip->open($docxPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:m="http://schemas.openxmlformats.org/officeDocument/2006/math">
  <w:body>
    <w:p><w:r><w:t>Turunan dari </w:t></w:r><m:oMath><m:r><m:t>f(x) = x^3</m:t></m:r></m:oMath><w:r><w:t> adalah?</w:t></w:r></w:p>
    <w:p><w:r><w:t>Pilihan: x^2 atau 3x^2 atau 3x atau x^3</w:t></w:r></w:p>
  </w:body>
</w:document>';
        $zip->addFromString('word/document.xml', $xml);
        $zip->close();

        $uploadedDocx = new \Illuminate\Http\UploadedFile($docxPath, 'math_auto.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true);
        $wordRes = $this->withSession($adminSession)->post('/admin/packages/pkg_utbk_2026/word/parse', [
            'word_file' => $uploadedDocx,
            'ai_refine' => '1',
        ]);
        $wordRes->assertStatus(200);
        $wordRes->assertSee('Turunan dari f(x) = x^3 adalah...');
        $wordRes->assertSee('3x^2');
        @unlink($docxPath);

        // 2. Semicolon-delimited CSV with custom headers imported directly
        $csvPath = tempnam(sys_get_temp_dir(), 'csv_semi_') . '.csv';
        file_put_contents($csvPath, "Pertanyaan;A;B;C;D;Kunci;Pembahasan\nBerapa 15 + 25?;30;35;40;45;C;15 + 25 = 40.\n");
        $uploadedCsv = new \Illuminate\Http\UploadedFile($csvPath, 'soal_semi.csv', 'text/csv', null, true);

        $csvRes = $this->withSession($adminSession)->post('/admin/packages/pkg_utbk_2026/import-excel', [
            'excel_file' => $uploadedCsv,
            'ai_refine' => '1',
        ]);
        $csvRes->assertRedirect('/admin/packages/pkg_utbk_2026/questions');
        $csvRes->assertSessionHas('success');

        $data = TryoutDataStore::read();
        $lastQ = collect($data['questions'])->last();
        $this->assertEquals('Berapa 15 + 25?', $lastQ['text']);
        $this->assertEquals('40', $lastQ['options']['C']);
        $this->assertEquals('C', $lastQ['correct_answer']);
        @unlink($csvPath);

        // 3. Unstructured Excel/CSV fallback to Gemini AI
        $rawCsvPath = tempnam(sys_get_temp_dir(), 'csv_raw_') . '.csv';
        file_put_contents($rawCsvPath, "Catatan Bank Soal UTBK\nSoal acak tanpa kolom standar: Turunan f(x)=x^3\n");
        $uploadedRawCsv = new \Illuminate\Http\UploadedFile($rawCsvPath, 'soal_acak.csv', 'text/csv', null, true);

        $rawRes = $this->withSession($adminSession)->post('/admin/packages/pkg_utbk_2026/import-excel', [
            'excel_file' => $uploadedRawCsv,
            'ai_refine' => '1',
        ]);
        $rawRes->assertRedirect('/admin/packages/pkg_utbk_2026/questions');
        $rawRes->assertSessionHas('success');

        $dataAfter = TryoutDataStore::read();
        $lastAiQ = collect($dataAfter['questions'])->last();
        $this->assertEquals('Turunan dari f(x) = x^3 adalah...', $lastAiQ['text']);
        @unlink($rawCsvPath);
    }

    public function test_csrf_token_mismatch_redirects_gracefully_instead_of_blank_419(): void
    {
        $handler = app(\Illuminate\Contracts\Debug\ExceptionHandler::class);

        $webReq = \Illuminate\Http\Request::create(
            '/admin/packages/pkg_utbk_2026/word/parse',
            'POST',
            [],
            [],
            [],
            ['HTTP_REFERER' => '/admin/packages/pkg_utbk_2026/questions']
        );
        $webReq->setLaravelSession(app('session.store'));

        $webRes = $handler->render($webReq, new \Illuminate\Session\TokenMismatchException('CSRF token mismatch.'));
        $this->assertEquals(302, $webRes->getStatusCode());
        $this->assertEquals('Halaman telah diperbarui karena sesi kedaluwarsa atau server baru di-update. Silakan kirim ulang formulir Anda.', session('error'));

        $jsonReq = \Illuminate\Http\Request::create(
            '/admin/packages/pkg_utbk_2026/word/parse',
            'POST',
            [],
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json']
        );
        $jsonRes = $handler->render($jsonReq, new \Illuminate\Session\TokenMismatchException('CSRF token mismatch.'));
        $this->assertEquals(419, $jsonRes->getStatusCode());
    }

    public function test_word_docx_with_auto_numbering_namespaces_and_legacy_doc_formats_work(): void
    {
        // 1. DOCX with custom namespaces (w14:, mc:AlternateContent) & automatic list numbering (numbering.xml)
        $docxPath = tempnam(sys_get_temp_dir(), 'num_') . '.docx';
        $zip = new \ZipArchive();
        $zip->open($docxPath, \ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"></Types>');
        $zip->addFromString('word/numbering.xml', '<?xml version="1.0" encoding="UTF-8"?>
            <w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
                <w:abstractNum w:abstractNumId="10">
                    <w:lvl w:ilvl="0"><w:start w:val="1"/><w:numFmt w:val="decimal"/></w:lvl>
                    <w:lvl w:ilvl="1"><w:start w:val="1"/><w:numFmt w:val="upperLetter"/></w:lvl>
                </w:abstractNum>
                <w:num w:numId="5"><w:abstractNumId w:val="10"/></w:num>
            </w:numbering>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?>
            <w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"
                        xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml"
                        xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006">
                <w:body>
                    <w:p w14:paraId="AAAA"><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="5"/></w:numPr></w:pPr>
                        <w:r><w:t>Hasil dari 12 + 8 adalah...</w:t></w:r>
                    </w:p>
                    <w:p><w:pPr><w:numPr><w:ilvl w:val="1"/><w:numId w:val="5"/></w:numPr></w:pPr><w:r><w:t>18</w:t></w:r></w:p>
                    <w:p><w:pPr><w:numPr><w:ilvl w:val="1"/><w:numId w:val="5"/></w:numPr></w:pPr><w:r><w:t>20</w:t></w:r></w:p>
                    <w:p><w:pPr><w:numPr><w:ilvl w:val="1"/><w:numId w:val="5"/></w:numPr></w:pPr><w:r><w:t>22</w:t></w:r></w:p>
                    <w:p><w:r><w:t>Kunci: B</w:t></w:r></w:p>
                </w:body>
            </w:document>');
        $zip->close();

        $docxExtracted = \App\Services\DocxQuestionExtractor::extract($docxPath, 'pkg_utbk_2026');
        $this->assertNotEmpty($docxExtracted['questions']);
        $this->assertEquals('Hasil dari 12 + 8 adalah...', $docxExtracted['questions'][0]['text']);
        $this->assertEquals('20', $docxExtracted['questions'][0]['options']['B'] ?? null);
        $this->assertEquals('B', $docxExtracted['questions'][0]['correct_answer']);
        @unlink($docxPath);

        // 2. Legacy .doc saved as RTF
        $rtfPath = tempnam(sys_get_temp_dir(), 'rtf_') . '.doc';
        file_put_contents($rtfPath, "{\\rtf1\\ansi{\\fonttbl\\f0 Arial;}\\pard 1. Ibukota Jawa Barat adalah...\\par A. Surabaya\\par B. Bandung\\par C. Semarang\\par Kunci: B\\par}");
        $rtfExtracted = \App\Services\DocxQuestionExtractor::extract($rtfPath, 'pkg_utbk_2026');
        $this->assertNotEmpty($rtfExtracted['questions']);
        $this->assertEquals('Ibukota Jawa Barat adalah...', $rtfExtracted['questions'][0]['text']);
        $this->assertEquals('Bandung', $rtfExtracted['questions'][0]['options']['B'] ?? null);
        @unlink($rtfPath);

        // 3. Legacy .doc saved as HTML
        $htmlDocPath = tempnam(sys_get_temp_dir(), 'htm_') . '.doc';
        file_put_contents($htmlDocPath, '<html><body><p>1. Rumus luas persegi sisi s adalah...</p><p>A. 4s</p><p>B. s^2</p><p>C. 2s</p><p>Kunci: B</p></body></html>');
        $htmlExtracted = \App\Services\DocxQuestionExtractor::extract($htmlDocPath, 'pkg_utbk_2026');
        $this->assertNotEmpty($htmlExtracted['questions']);
        $this->assertEquals('Rumus luas persegi sisi s adalah...', $htmlExtracted['questions'][0]['text']);
        @unlink($htmlDocPath);

        // 4. Genuine OLE2 binary .doc (minimal 512-byte header + FAT + Dir + WordDocument stream with fcMin..fcMac)
        $olePath = tempnam(sys_get_temp_dir(), 'ole_') . '.doc';
        $textPayload = "1. Nilai sin 90 derajat adalah...\rA. 0\rB. 1\rC. 0.5\rKunci: B\r";
        $fcMin = 0x400;
        $fcMac = $fcMin + strlen($textPayload);
        $wordStream = str_repeat("\x00", $fcMin) . $textPayload;
        $wordStream = str_pad($wordStream, (int) ceil(strlen($wordStream) / 512) * 512, "\x00");
        $wordSectorsCount = intdiv(strlen($wordStream), 512);

        // Sector layout: sec 0..k-1 = WordDocument, sec k = Dir, sec k+1 = FAT
        $dirSecId = $wordSectorsCount;
        $fatSecId = $wordSectorsCount + 1;

        $header = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\x00", 16)
            . pack('vv', 0x003E, 0x0003) // minor/major version
            . pack('v', 0xFFFE)          // little endian
            . pack('vv', 9, 6)           // sector shift 512, mini 64
            . str_repeat("\x00", 6)
            . pack('VV', 0, 1)           // csectDir, csectFat
            . pack('V', $dirSecId)       // sectDirStart
            . pack('VV', 0, 4096)        // signature, miniCutoff
            . pack('VVVV', 0xFFFFFFFE, 0, 0xFFFFFFFE, 0);
        // Write fcMin / fcMac into WordDocument FIB
        $wordStream = substr_replace($wordStream, pack('VV', $fcMin, $fcMac), 0x18, 8);

        $difat = pack('V', $fatSecId) . str_repeat("\xFF\xFF\xFF\xFF", 108);
        $header = str_pad($header . $difat, 512, "\xFF");

        // Directory: Entry 0 Root Entry, Entry 1 WordDocument
        $rootName = mb_convert_encoding("Root Entry\x00", 'UTF-16LE', 'UTF-8');
        $rootEntry = str_pad($rootName, 64, "\x00")
            . pack('v', strlen($rootName)) . chr(5) . chr(1) . str_repeat("\xFF", 12)
            . str_repeat("\x00", 36) . pack('VV', 0xFFFFFFFE, 0) . "\x00\x00\x00\x00";
        $wdName = mb_convert_encoding("WordDocument\x00", 'UTF-16LE', 'UTF-8');
        $wdEntry = str_pad($wdName, 64, "\x00")
            . pack('v', strlen($wdName)) . chr(2) . chr(1) . str_repeat("\xFF", 12)
            . str_repeat("\x00", 36) . pack('VV', 0, strlen($wordStream)) . "\x00\x00\x00\x00";
        $dirSector = str_pad($rootEntry . $wdEntry, 512, "\x00");

        // FAT sector
        $fatData = '';
        for ($s = 0; $s < $wordSectorsCount; $s++) {
            $next = ($s + 1 < $wordSectorsCount) ? ($s + 1) : 0xFFFFFFFE;
            $fatData .= pack('V', $next);
        }
        $fatData .= pack('V', 0xFFFFFFFE); // dirSecId
        $fatData .= pack('V', 0xFFFFFFFD); // fatSecId
        $fatSector = str_pad($fatData, 512, "\xFF");

        file_put_contents($olePath, $header . $wordStream . $dirSector . $fatSector);
        $oleExtracted = \App\Services\DocxQuestionExtractor::extract($olePath, 'pkg_utbk_2026');
        $this->assertNotEmpty($oleExtracted['questions']);
        $this->assertEquals('Nilai sin 90 derajat adalah...', $oleExtracted['questions'][0]['text']);
        $this->assertEquals('1', $oleExtracted['questions'][0]['options']['B'] ?? null);
        @unlink($olePath);

        // 5. Image-only DOCX (screenshots pasted in Word with zero text) parsed via Gemini Multimodal AI
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];
        $this->withSession($adminSession)->post('/admin/ai-settings', ['gemini_api_key' => 'AQ.TestImageDocxKey']);

        \Illuminate\Support\Facades\Http::fake([
            'generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'questions' => [[
                                    'number' => 1,
                                    'type' => 'pg',
                                    'text' => 'Jika 3x = 15, maka nilai x adalah...',
                                    'options' => ['A' => '3', 'B' => '5', 'C' => '7'],
                                    'correct_answer' => 'B',
                                    'explanation' => '15 / 3 = 5',
                                ]],
                            ]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $imgDocxPath = tempnam(sys_get_temp_dir(), 'imgdoc_') . '.docx';
        $iz = new \ZipArchive();
        $iz->open($imgDocxPath, \ZipArchive::CREATE);
        $iz->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r/></w:p></w:body></w:document>');
        $iz->addFromString('word/media/image1.png', str_repeat("\x89PNG\r\n\x1a\nDATA", 80));
        $iz->close();

        $upload = new \Illuminate\Http\UploadedFile($imgDocxPath, 'soal_gambar.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true);
        $res = $this->withSession($adminSession)->post('/admin/packages/pkg_utbk_2026/word/parse', [
            'word_file' => $upload,
            'ai_refine' => '1',
        ]);
        $res->assertStatus(200);
        $res->assertSee('Jika 3x = 15, maka nilai x adalah...');
        @unlink($imgDocxPath);
    }

    public function test_gemini_uses_3_5_flash_lite_and_falls_back_on_deprecated_model(): void
    {
        $this->assertEquals('gemini-3.5-flash-lite', \App\Services\AiQuestionService::DEFAULT_MODEL);

        \App\Services\AiQuestionService::saveApiKey('AQ.TestFallbackKey');

        \Illuminate\Support\Facades\Http::fake([
            '*/models/gemini-3.5-flash-lite:generateContent' => \Illuminate\Support\Facades\Http::response([
                'error' => ['message' => 'This model is not found or deprecated.'],
            ], 404),
            '*/models/gemini-2.5-flash-lite:generateContent' => \Illuminate\Support\Facades\Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'questions' => [[
                                    'number' => 1,
                                    'type' => 'pg',
                                    'text' => 'Siapakah presiden pertama RI?',
                                    'options' => ['A' => 'Soekarno', 'B' => 'Hatta'],
                                    'correct_answer' => 'A',
                                    'explanation' => 'Ir. Soekarno adalah presiden pertama RI.',
                                ]],
                            ]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $res = \App\Services\AiQuestionService::extractQuestionsFromTextWithAi('1. Siapakah presiden pertama RI? A. Soekarno B. Hatta');
        $this->assertTrue($res['success']);
        $this->assertEquals('Siapakah presiden pertama RI?', $res['questions'][0]['text']);
    }

    public function test_latex_cleanup_preserves_fractions_cleans_sets_and_saves_matrix_tf(): void
    {
        $refined = \App\Services\PdfQuestionExtractor::aiRefineQuestion([
            'number' => 1,
            'type' => 'pg',
            'text' => '$P = \{x \mid 2 \le x < 8, x \in \text{bilangan prima}\}$ dan $\frac{8^5 a^3 b^4}{2^8 a b^5}$',
            'options' => [
                'A' => '\{5\}',
                'B' => '\{2, 5, 7\}',
                'C' => '\frac{a^4}{2^6 b^2}',
                'D' => '$1\frac{1}{5}$',
                'E' => '1\frac{4}{5}',
            ],
            'correct_answer' => 'B',
            'explanation' => 'Himpunan $P = \{2, 3, 5, 7\}$. Maka $Q \cup R = \{1, 2, 5, 7, 9, 10\}$ dan $\angle BCD = 110^\circ$.',
            'statements' => [
                'Sin β = 3/4',
                'Cos β = $\frac{\sqrt{7}}{4}$',
                'Tan β = $\frac{3\sqrt{7}}{7}$',
            ],
        ]);

        $this->assertStringContainsString('P = {x | 2 ≤ x < 8, x ∈ bilangan prima}', $refined['text']);
        $this->assertStringContainsString('$\frac{8^5 a^3 b^4}{2^8 a b^5}$', $refined['text']);
        $this->assertEquals('{5}', $refined['options']['A']);
        $this->assertEquals('{2, 5, 7}', $refined['options']['B']);
        $this->assertEquals('$\frac{a^4}{2^6 b^2}$', $refined['options']['C']);
        $this->assertEquals('$1\frac{1}{5}$', $refined['options']['D']);
        $this->assertEquals('$1\frac{4}{5}$', $refined['options']['E']);
        $this->assertStringContainsString('Q ∪ R = {1, 2, 5, 7, 9, 10}', $refined['explanation']);
        $this->assertStringContainsString('∠BCD = 110°', $refined['explanation']);
        $this->assertEquals('Cos β = $\frac{\sqrt{7}}{4}$', $refined['statements'][1]);
        $this->assertEquals('Tan β = $\frac{3\sqrt{7}}{7}$', $refined['statements'][2]);

        // Matrix TF extracted & saved from pdf_preview
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];
        $saveRes = $this->withSession($adminSession)->post('/admin/packages/pkg_utbk_2026/pdf/save', [
            'questions' => [[
                'type' => 'matrix_tf',
                'text' => 'Fungsi F(x) = 4(x^2 - 8x + 12). Tentukan benar atau salah.',
                'matrix_statements' => [
                    'grafik fungsi f terbuka ke atas',
                    'grafik fungsi f memotong garis y = -18',
                ],
                'correct_matrix' => ['Benar', 'Salah'],
                'explanation' => 'Koefisien x^2 positif sehingga terbuka ke atas.',
            ]],
        ]);
        $saveRes->assertRedirect('/admin/packages/pkg_utbk_2026/questions');

        $dataAfter = TryoutDataStore::read();
        $saved = collect($dataAfter['questions'])->last();
        $this->assertEquals('matrix_tf', $saved['type']);
        $this->assertCount(2, $saved['statements']);
        $this->assertEquals(['0' => 'Benar', '1' => 'Salah'], $saved['correct_answer']);
    }

    public function test_ai_recovers_missing_question_numbers_and_sorts_1_to_12_in_exact_order(): void
    {
        \App\Services\AiQuestionService::saveApiKey('AQ.TestRecoveryKey');

        // Build raw text containing 12 numbered questions
        $rawLines = [];
        for ($n = 1; $n <= 12; $n++) {
            $rawLines[] = "{$n}. Pertanyaan nomor {$n} tentang matematika? A. 1 B. 2 C. 3";
        }
        $rawText = implode("\n", $rawLines);

        // Simulate pass 1 returning only 8 out-of-order questions (skipping 5, 10, 11, 12),
        // and pass 2 recovering the missing 4 questions.
        $pass1Payload = ['questions' => []];
        foreach ([4, 1, 3, 2, 8, 6, 9, 7] as $n) {
            $pass1Payload['questions'][] = [
                'number' => $n,
                'type' => 'pg',
                'text' => "Soal nomor {$n}",
                'options' => ['A' => '1', 'B' => '2'],
                'correct_answer' => 'A',
                'explanation' => "Pembahasan nomor {$n}",
            ];
        }

        $pass2Payload = ['questions' => []];
        foreach ([12, 5, 11, 10] as $n) {
            $pass2Payload['questions'][] = [
                'number' => $n,
                'type' => 'matrix_tf',
                'text' => "Soal tabel nomor {$n}",
                'statements' => ["Pernyataan {$n}A", "Pernyataan {$n}B"],
                'correct_answer' => ['0' => 'Benar', '1' => 'Salah'],
                'explanation' => "Pembahasan tabel nomor {$n}",
            ];
        }

        \Illuminate\Support\Facades\Http::fake([
            'generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::sequence()
                ->push(['candidates' => [['content' => ['parts' => [['text' => json_encode($pass1Payload)]]]]]], 200)
                ->push(['candidates' => [['content' => ['parts' => [['text' => json_encode($pass2Payload)]]]]]], 200),
        ]);

        $res = \App\Services\AiQuestionService::extractQuestionsFromTextWithAi($rawText, 'PDF (.pdf)');
        $this->assertTrue($res['success']);
        $this->assertCount(12, $res['questions']);
        $this->assertEquals(range(1, 12), array_column($res['questions'], 'number'));
        $this->assertEquals('matrix_tf', $res['questions'][4]['type']);  // Soal 5
        $this->assertEquals('matrix_tf', $res['questions'][11]['type']); // Soal 12

        // Checkbox glyph options also parse in local stream parser
        $checkboxText = "9. Pada pukul berapa populasi stabil?\n☐ 10.00\n☐ 12.00\n☐ 14.00\nKunci: B";
        $parsedCb = \App\Services\PdfQuestionExtractor::parseQuestionsStream($checkboxText, 'pkg_utbk_2026');
        $this->assertCount(1, $parsedCb);
        $this->assertEquals('12.00', $parsedCb[0]['options']['B'] ?? null);
    }

    public function test_50_questions_chunked_extraction_and_batch_refinement(): void
    {
        \App\Services\AiQuestionService::saveApiKey('AQ.Test50QuestionsKey');

        // Build a 50-question document text
        $docLines = [];
        for ($n = 1; $n <= 50; $n++) {
            $docLines[] = "{$n}. Berapakah hasil perhitungan ke-{$n}? A. {$n} B. " . ($n + 1) . " C. " . ($n + 2) . " D. " . ($n + 3);
        }
        $largeRawText = implode("\n", $docLines);

        // Mock Http::pool + Http::post dynamically based on prompt content so each chunk returns its slice
        \Illuminate\Support\Facades\Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $body = json_decode($request->body(), true);
            $fullPrompt = '';
            foreach (($body['contents'][0]['parts'] ?? []) as $p) {
                $fullPrompt .= ($p['text'] ?? '') . "\n";
            }

            $questionsOut = [];
            if (preg_match('/Bagian teks \d+/', $fullPrompt)) {
                preg_match_all('/(?:^|\n)(\d+)\.\s+Berapakah hasil perhitungan ke-\d+\?/m', $fullPrompt, $m);
                foreach (array_unique(array_map('intval', $m[1] ?? [])) as $num) {
                    $questionsOut[] = [
                        'number' => $num,
                        'type' => 'pg',
                        'text' => "Berapakah hasil perhitungan ke-{$num}?",
                        'options' => ['A' => (string) $num, 'B' => (string) ($num + 1), 'C' => (string) ($num + 2), 'D' => (string) ($num + 3)],
                        'correct_answer' => 'A',
                        'explanation' => "Pembahasan soal {$num}.",
                    ];
                }
            } else {
                // refineQuestionsWithAi batch payload
                $lastLine = trim(substr($fullPrompt, strrpos($fullPrompt, '[') ?: 0));
                $items = json_decode($lastLine, true) ?: [];
                foreach ($items as $it) {
                    $questionsOut[] = [
                        'index' => $it['index'],
                        'text' => $it['text'],
                        'options' => $it['options'],
                        'explanation' => $it['explanation'] . ' (Dirapikan)',
                    ];
                }
            }

            return \Illuminate\Support\Facades\Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode(['questions' => $questionsOut]),
                        ]],
                    ],
                ]],
            ], 200);
        });

        $res = \App\Services\AiQuestionService::extractQuestionsFromTextWithAi($largeRawText, 'Word (.docx)');
        $this->assertTrue($res['success']);
        $this->assertCount(50, $res['questions']);
        $this->assertEquals(range(1, 50), array_column($res['questions'], 'number'));

        // Batch refine all 50 questions cleanly (runs in 15-item chunks)
        $refined = \App\Services\AiQuestionService::refineQuestionsWithAi($res['questions']);
        $this->assertTrue($refined['used_ai']);
        $this->assertCount(50, $refined['questions']);
        $this->assertStringContainsString('(Dirapikan)', $refined['questions'][49]['explanation']);
    }

    public function test_images_map_to_exact_question_numbers_via_docx_rels_and_never_steal_across_pages(): void
    {
        // 1. DOCX with 2 out-of-order media files + 1 text-only question mentioning "grafik" in between
        $docxPath = tempnam(sys_get_temp_dir(), 'imgrel_') . '.docx';
        $zip = new \ZipArchive();
        $zip->open($docxPath, \ZipArchive::CREATE);
        $zip->addFromString('word/media/image1.png', str_repeat('IMG_ONE_', 80));
        $zip->addFromString('word/media/image2.png', str_repeat('IMG_TWO_', 80));
        $zip->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>
            <Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
                <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image1.png"/>
                <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image2.png"/>
            </Relationships>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?>
            <w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"
                        xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"
                        xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">
                <w:body>
                    <w:p><w:r><w:t>1. Perhatikan bangun pada soal pertama ini:</w:t></w:r><w:drawing><a:blip r:embed="rId2"/></w:drawing></w:p>
                    <w:p><w:r><w:t>A. Benar</w:t></w:r></w:p>
                    <w:p><w:r><w:t>2. Grafik fungsi f(x) = x^2 - 4 terbuka ke...</w:t></w:r></w:p>
                    <w:p><w:r><w:t>A. Atas</w:t></w:r></w:p>
                    <w:p><w:r><w:t>3. Perhatikan gambar ketiga ini:</w:t></w:r><w:drawing><a:blip r:embed="rId1"/></w:drawing></w:p>
                    <w:p><w:r><w:t>A. Cukup</w:t></w:r></w:p>
                </w:body>
            </w:document>');
        $zip->close();

        $extracted = \App\Services\DocxQuestionExtractor::extract($docxPath, 'pkg_utbk_2026');
        $this->assertCount(3, $extracted['questions']);
        $this->assertStringContainsString('image2.png', (string) $extracted['questions'][0]['image']);
        $this->assertNull($extracted['questions'][1]['image']);
        $this->assertStringContainsString('image1.png', (string) $extracted['questions'][2]['image']);
        @unlink($docxPath);

        // 2. PDF assignExtractedImages respects AI image_index and does NOT steal page 2 diagram for page 1 text question
        $controller = app(\App\Http\Controllers\AdminController::class);
        $assignMethod = new \ReflectionMethod($controller, 'assignExtractedImages');
        $assignMethod->setAccessible(true);

        $questions = [
            ['number' => 5, 'page' => 1, 'has_diagram' => false, 'image_index' => null, 'text' => 'Fungsi grafik f terbuka ke atas', 'image' => null],
            ['number' => 6, 'page' => 1, 'has_diagram' => true, 'image_index' => 0, 'text' => 'Toko roti menawarkan paket cupcake', 'image' => null],
            ['number' => 7, 'page' => 2, 'has_diagram' => true, 'image_index' => 1, 'text' => 'Daerah yang diarsir pada gambar', 'image' => null],
        ];
        $diagrams = [
            ['url' => '/uploads/questions/cupcake_p1.png', 'page' => 1],
            ['url' => '/uploads/questions/grafik_p2.png', 'page' => 2],
        ];
        $assignMethod->invokeArgs($controller, [&$questions, $diagrams, true]);

        $this->assertNull($questions[0]['image']); // Q5 text-only must NOT steal Q6 or Q7's image
        $this->assertEquals('/uploads/questions/cupcake_p1.png', $questions[1]['image']);
        $this->assertEquals('/uploads/questions/grafik_p2.png', $questions[2]['image']);

        // 3. parsePdfImagesList ignores smask/stencil metadata entries properly when parsing pdfimages -list
        $listMethod = new \ReflectionMethod(\App\Services\PdfQuestionExtractor::class, 'parsePdfImagesList');
        $listMethod->setAccessible(true);
        $meta = $listMethod->invoke(null, "page   num  type   width height color comp bpc\n------------------------------------------------\n   1     0  image    400   250  rgb     3   8\n   1     1  smask    400   250  gray    1   8\n   2     2  image    500   300  rgb     3   8\n");
        $this->assertEquals('image', $meta[0]['type']);
        $this->assertEquals('smask', $meta[1]['type']);
        $this->assertEquals(2, $meta[2]['page']);
    }

    public function test_scanned_30_question_pdf_recovers_all_30_when_initial_pass_stops_at_19(): void
    {
        \App\Services\AiQuestionService::saveApiKey('AQ.Test30RecoveryKey');

        $pdfPath = tempnam(sys_get_temp_dir(), 'scan30_') . '.pdf';
        file_put_contents($pdfPath, "%PDF-1.4\n%Mock scanned 30-question PDF\n%%EOF");

        $first19 = [];
        for ($n = 1; $n <= 19; $n++) {
            $first19[] = [
                'number' => $n,
                'type' => 'pg',
                'text' => "Soal scan nomor {$n}",
                'options' => ['A' => '1', 'B' => '2'],
                'correct_answer' => 'A',
                'explanation' => "Pembahasan {$n}",
            ];
        }

        $rest20to29 = [];
        for ($n = 20; $n <= 29; $n++) {
            $rest20to29[] = [
                'number' => $n,
                'type' => 'pg',
                'text' => "Soal scan nomor {$n}",
                'options' => ['A' => '1', 'B' => '2'],
                'correct_answer' => 'B',
                'explanation' => "Pembahasan {$n}",
            ];
        }

        $last30 = [[
            'number' => 30,
            'type' => 'pg',
            'text' => 'Soal scan nomor 30',
            'options' => ['A' => '1', 'B' => '2'],
            'correct_answer' => 'A',
            'explanation' => 'Pembahasan 30',
        ]];

        \Illuminate\Support\Facades\Http::fake([
            'generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::sequence()
                ->push(['candidates' => [['content' => ['parts' => [['text' => json_encode(['last_question_number' => 30, 'questions' => $first19])]]]]]], 200)
                ->push(['candidates' => [['content' => ['parts' => [['text' => json_encode(['last_question_number' => 30, 'questions' => $rest20to29])]]]]]], 200)
                ->push(['candidates' => [['content' => ['parts' => [['text' => json_encode(['last_question_number' => 30, 'questions' => $last30])]]]]]], 200),
        ]);

        // Even with completely empty rawText (100% scanned PDF), last_question_number=30 triggers batched recovery for 20..30
        $res = \App\Services\AiQuestionService::extractQuestionsFromPdfWithAi($pdfPath, '', 'Paket 30 Soal');
        @unlink($pdfPath);

        $this->assertTrue($res['success']);
        $this->assertCount(30, $res['questions']);
        $this->assertEquals(range(1, 30), array_column($res['questions'], 'number'));
    }

    public function test_excel_bom_title_row_html_xls_and_invalid_utf8_never_error(): void
    {
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];

        // 1. CSV with UTF-8 BOM + decorative Title Row on Row 1 + true Header on Row 3 (no Tipe column)
        $bomCsvPath = tempnam(sys_get_temp_dir(), 'bom_') . '.csv';
        $bomCsvContent = "\xEF\xBB\xBFBANK SOAL TRY OUT SNBT 2026;\n;\nNo;Pertanyaan;Opsi A;Opsi B;Opsi C;Kunci\n1;Berapa 9 x 9?;72;81;90;B\n";
        file_put_contents($bomCsvPath, $bomCsvContent);

        $csvUpload = new \Illuminate\Http\UploadedFile($bomCsvPath, 'snbt_bom.csv', 'application/octet-stream', null, true);
        $csvRes = $this->withSession($adminSession)->post('/admin/packages/pkg_utbk_2026/import-excel', [
            'excel_file' => $csvUpload,
            'ai_refine' => '0',
        ]);
        $csvRes->assertRedirect('/admin/packages/pkg_utbk_2026/questions');
        $csvRes->assertSessionHas('success');

        $dataAfterCsv = TryoutDataStore::read();
        $lastQ = collect($dataAfterCsv['questions'])->last();
        $this->assertEquals('Berapa 9 x 9?', $lastQ['text']);
        $this->assertEquals('81', $lastQ['options']['B'] ?? null);
        $this->assertEquals('B', $lastQ['correct_answer']);
        @unlink($bomCsvPath);

        // 2. HTML table exported with .xls extension
        $htmlXlsPath = tempnam(sys_get_temp_dir(), 'htmlxls_') . '.xls';
        file_put_contents($htmlXlsPath, '<html><body><table><tr><th>Pertanyaan</th><th>A</th><th>B</th><th>Kunci</th></tr><tr><td>Hasil 10 + 15 adalah?</td><td>20</td><td>25</td><td>B</td></tr></table></body></html>');
        $xlsUpload = new \Illuminate\Http\UploadedFile($htmlXlsPath, 'export_table.xls', 'text/html', null, true);
        $xlsRes = $this->withSession($adminSession)->post('/admin/packages/pkg_utbk_2026/import-excel', [
            'excel_file' => $xlsUpload,
            'ai_refine' => '0',
        ]);
        $xlsRes->assertRedirect('/admin/packages/pkg_utbk_2026/questions');
        $xlsRes->assertSessionHas('success');
        $dataAfterXls = TryoutDataStore::read();
        $this->assertEquals('Hasil 10 + 15 adalah?', collect($dataAfterXls['questions'])->last()['text']);
        @unlink($htmlXlsPath);

        // 3. Invalid non-UTF-8 bytes fed to Gemini extraction must never throw JSON encoding error
        \App\Services\AiQuestionService::saveApiKey('AQ.TestUtf8Key');
        \Illuminate\Support\Facades\Http::fake([
            'generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'questions' => [[
                                    'number' => 1,
                                    'type' => 'pg',
                                    'text' => 'Soal bersih setelah sanitasi UTF-8',
                                    'options' => ['A' => '1', 'B' => '2'],
                                    'correct_answer' => 'A',
                                    'explanation' => 'Ok',
                                ]],
                            ]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $dirtyText = "1. Soal dengan byte rusak \x80\xFE\xFF dan simbol valid?";
        $aiUtf8 = \App\Services\AiQuestionService::extractQuestionsFromTextWithAi($dirtyText);
        $this->assertTrue($aiUtf8['success']);
        $this->assertEquals('Soal bersih setelah sanitasi UTF-8', $aiUtf8['questions'][0]['text']);

        // 4. Corrupt/empty Word and PDF fail cleanly with flash error (never 500)
        $badWordPath = tempnam(sys_get_temp_dir(), 'badword_') . '.docx';
        file_put_contents($badWordPath, "\x00\x01\x02");
        $badWordUpload = new \Illuminate\Http\UploadedFile($badWordPath, 'rusak.docx', 'application/octet-stream', null, true);
        $badWordRes = $this->withSession($adminSession)->post('/admin/packages/pkg_utbk_2026/word/parse', [
            'word_file' => $badWordUpload,
        ]);
        $badWordRes->assertStatus(302);
        $badWordRes->assertSessionHas('error');
        @unlink($badWordPath);
    }

    public function test_all_math_formula_types_render_cleanly_including_symbol_pua_and_multiline_cases(): void
    {
        $refined = \App\Services\PdfQuestionExtractor::aiRefineQuestion([
            'number' => 11,
            'type' => 'pg',
            'text' => "Diketahui \u{F0D0}BAD = 70^{\circ}, H_2O, serta sistem:\n" . '\[\begin{cases} x + 2y \le 8 \\ 3x + 2y \le 12 \end{cases}\]',
            'options' => [
                'A' => '\lim_{x \to 2} \frac{x^2 - 4}{x - 2}',
                'B' => '\begin{pmatrix} 1 & 2 \\\\ 3 & 4 \end{pmatrix}',
                'C' => '\(90^{\circ}\)',
            ],
            'correct_answer' => 'A',
            'explanation' => "**Langkah:**\n" . "\$\$\\begin{cases}\nx + 2y = 8 \\\\\n3x + 2y = 12\n\\end{cases}\$\$",
        ]);

        $this->assertStringContainsString('∠BAD = 70°', $refined['text']);
        $this->assertStringContainsString('$$\begin{cases}', $refined['text']);
        $this->assertStringContainsString('$\lim_{x → 2} \frac{x^2 - 4}{x - 2}$', $refined['options']['A']);
        $this->assertStringContainsString('$\begin{pmatrix} 1 & 2 \\\\ 3 & 4 \end{pmatrix}$', $refined['options']['B']);
        $this->assertEquals('90°', $refined['options']['C']);

        // renderSafeMathHtml collapses newlines inside $$...$$ so <br> never breaks KaTeX auto-render, while converting outside \n to <br>
        $html = \App\Services\PdfQuestionExtractor::renderSafeMathHtml($refined['explanation'], true);
        $this->assertStringContainsString('<b>Langkah:</b><br />', $html);
        $this->assertStringContainsString('$$\begin{cases} x + 2y = 8 \\\\ 3x + 2y = 12 \end{cases}$$', $html);
        $this->assertStringNotContainsString("\n", explode('$$', $html)[1]);

        // Recover single-backslash LaTeX inside raw Gemini JSON ("\times", "\text{ cm}", "\frac{1}{2}") AND already-mangled "48 imes 1 ext{ cm}^3"
        \App\Services\AiQuestionService::saveApiKey('AQ.TestJsonEscape');
        $rawUnescapedGeminiJson = '{"questions":[{"number":1,"type":"pg","text":"Hitung \frac{1}{2} dari 48 \times 1 \text{ cm}^3","options":{"A":"24 cm^3","B":"48 imes 1 ext{ cm}^3"},"correct_answer":"A","explanation":"Volume penampung = 48 \times 1 \text{ cm}^3 = 48 \text{ cm}^3. Hasil = \frac{1}{2} \times 48 = 24."}]}';
        \Illuminate\Support\Facades\Http::fake([
            'generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
                'candidates' => [['content' => ['parts' => [['text' => $rawUnescapedGeminiJson]]]]],
            ], 200),
        ]);

        $aiRes = \App\Services\AiQuestionService::extractQuestionsFromTextWithAi('1. Hitung 1/2 dari 48 x 1 cm^3');
        $this->assertTrue($aiRes['success']);
        $qOut = $aiRes['questions'][0];
        $this->assertStringNotContainsString('imes', $qOut['explanation']);
        $this->assertStringNotContainsString('ext{', $qOut['explanation']);
        $this->assertStringContainsString('48 × 1 cm³ = 48 cm³', $qOut['explanation']);
        $this->assertStringContainsString('\frac{1}{2}', $qOut['text']);
        $this->assertEquals('48 × 1 cm³', $qOut['options']['B']);

        // Bare exponents outside KaTeX blocks render as raised HTML superscripts (x^3 -> x<sup>3</sup>)
        $expHtml = \App\Services\PdfQuestionExtractor::renderSafeMathHtml('Jika g(x) = x - 1 dan (f ◦ g)(x) = x^3 - 4x, 10^{-5}, dan x^(n-1)', false);
        $this->assertStringContainsString('x<sup>3</sup> - 4x', $expHtml);
        $this->assertStringContainsString('10<sup>-5</sup>', $expHtml);
        $this->assertStringContainsString('x<sup>n-1</sup>', $expHtml);
    }

    public function test_multi_section_restarted_numbering_keeps_all_30_distinct_questions(): void
    {
        \App\Services\AiQuestionService::saveApiKey('AQ.TestMultiSectionKey');

        // Section 1: Soal 1..15 (Literasi Bahasa Indonesia), Section 2: Soal 1..15 (Matematika)
        $all30 = [];
        for ($n = 1; $n <= 15; $n++) {
            $all30[] = [
                'number' => $n,
                'page' => 1,
                'type' => 'pg',
                'text' => "Soal Bahasa Indonesia nomor {$n}: gagasan utama paragraf ke-{$n}?",
                'options' => ['A' => 'Kalimat 1', 'B' => 'Kalimat 2'],
                'correct_answer' => 'A',
                'explanation' => "Pembahasan B.Indo {$n}",
            ];
        }
        for ($n = 1; $n <= 15; $n++) {
            $all30[] = [
                'number' => $n,
                'page' => 3,
                'type' => 'pg',
                'text' => "Soal Matematika nomor {$n}: hasil dari {$n} + " . ($n * 2) . ' adalah?',
                'options' => ['A' => (string) ($n * 3), 'B' => '0'],
                'correct_answer' => 'A',
                'explanation' => "Pembahasan Mat {$n}",
            ];
        }

        // Also include an identical overlapping duplicate of Bahasa Indonesia #1 (must merge to 1, leaving 30 total)
        $all30[] = [
            'number' => 1,
            'page' => 1,
            'type' => 'pg',
            'text' => 'Soal Bahasa Indonesia nomor 1: gagasan utama paragraf ke-1?',
            'options' => ['A' => 'Kalimat 1'],
            'correct_answer' => 'A',
            'explanation' => 'Dup',
        ];

        \Illuminate\Support\Facades\Http::fake([
            'generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode(['last_question_number' => 15, 'questions' => $all30]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $res = \App\Services\AiQuestionService::extractQuestionsFromTextWithAi('Paket Tryout Gabungan 2 Subtes (30 Soal)');
        $this->assertTrue($res['success']);
        $this->assertCount(30, $res['questions']);
        $this->assertStringContainsString('Bahasa Indonesia nomor 1:', $res['questions'][0]['text']);
        $this->assertStringContainsString('Matematika nomor 1:', $res['questions'][15]['text']);
    }

    public function test_question_type_normalization_fixes_mcma_matrix_tf_excel_and_local_stream(): void
    {
        \App\Services\AiQuestionService::saveApiKey('AQ.TestTypeNormKey');

        // 1. AI returning noisy/mismatched question types
        $aiPayload = [
            'last_question_number' => 4,
            'questions' => [
                [
                    'number' => 1,
                    'type' => 'pg', // mislabeled PG with checkboxes & numeric list options & "A dan C"
                    'text' => 'Pilih lebih dari satu pernyataan waktu populasi stabil:',
                    'options' => ['☐ 10.00', '☐ 12.00', '☐ 14.00', '☐ 16.00'],
                    'correct_answer' => 'A dan C',
                    'explanation' => 'Kunci A dan C.',
                ],
                [
                    'number' => 2,
                    'type' => 'tf', // mislabeled single 'tf' even though statements array has 3 object rows
                    'text' => 'Tentukan sesuai atau tidak sesuai untuk pernyataan berikut:',
                    'statements' => [
                        ['statement' => 'Grafik terbuka ke atas', 'answer' => 'Sesuai'],
                        ['statement' => 'Memotong garis y = -18', 'answer' => 'Tidak Sesuai'],
                        ['statement' => 'Tidak melalui kuadran III', 'answer' => 'Benar'],
                    ],
                    'explanation' => 'Analisis parabola.',
                ],
                [
                    'number' => 3,
                    'type' => 'pg', // mislabeled PG when options are literally only Benar / Salah
                    'text' => 'Jumlah sudut dalam segitiga adalah 180 derajat.',
                    'options' => ['A' => 'Benar', 'B' => 'Salah'],
                    'correct_answer' => 'Benar',
                    'explanation' => 'Total sudut segitiga Euclidean = 180°.',
                ],
                [
                    'number' => 4,
                    'type' => 'pg', // legitimate PG (1)(2)(3) question with A-E choices stays 'pg'
                    'text' => 'Diketahui (1) x > 0, (2) x genap. Yang benar adalah...',
                    'options' => ['A' => '(1) dan (2)', 'B' => '(1) saja', 'C' => '(2) saja', 'D' => 'Tidak ada'],
                    'correct_answer' => 'A',
                    'explanation' => 'Keduanya benar.',
                ],
            ],
        ];

        \Illuminate\Support\Facades\Http::fake([
            'generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode($aiPayload)]]]]],
            ], 200),
        ]);

        $res = \App\Services\AiQuestionService::extractQuestionsFromTextWithAi('Tes Normalisasi Tipe');
        $this->assertTrue($res['success']);
        $this->assertCount(4, $res['questions']);

        // Q1 -> promoted to mcma with A..D keys and ['A', 'C']
        $this->assertEquals('mcma', $res['questions'][0]['type']);
        $this->assertEquals('10.00', $res['questions'][0]['options']['A']);
        $this->assertEquals(['A', 'C'], $res['questions'][0]['correct_answer']);

        // Q2 -> promoted to matrix_tf with 3 clean string statements and Benar/Salah keys
        $this->assertEquals('matrix_tf', $res['questions'][1]['type']);
        $this->assertCount(3, $res['questions'][1]['statements']);
        $this->assertEquals(['0' => 'Benar', '1' => 'Salah', '2' => 'Benar'], $res['questions'][1]['correct_answer']);

        // Q3 -> converted to tf
        $this->assertEquals('tf', $res['questions'][2]['type']);
        $this->assertEquals('Benar', $res['questions'][2]['correct_answer']);

        // Q4 -> stays pg
        $this->assertEquals('pg', $res['questions'][3]['type']);
        $this->assertEquals('A', $res['questions'][3]['correct_answer']);

        // 2. Local PdfQuestionExtractor stream detection for checkbox MCMA and matrix_tf tables
        $streamText = "1. Pada pukul berapa populasi stabil?\n☐ 10.00\n☐ 12.00\n☐ 14.00\nKunci: A, C\n"
            . "2. Tentukan benar atau salah pernyataan berikut:\nPernyataan | Benar | Salah\n"
            . "Grafik terbuka ke atas\nMemotong garis y = -18\nKunci: Benar, Salah";
        $localParsed = \App\Services\PdfQuestionExtractor::parseQuestionsStream($streamText, 'pkg_utbk_2026');
        $this->assertCount(2, $localParsed);
        $this->assertEquals('mcma', $localParsed[0]['type']);
        $this->assertEquals('matrix_tf', $localParsed[1]['type']);
        $this->assertCount(2, $localParsed[1]['statements']);
        $this->assertEquals(['0' => 'Benar', '1' => 'Salah'], $localParsed[1]['correct_answer']);

        // 3. Excel CSV import supporting matrix_tf and PGK alias
        $csvPath = tempnam(sys_get_temp_dir(), 'csvtype_') . '.csv';
        file_put_contents($csvPath, "No,Tipe Soal,Pertanyaan,Opsi A,Opsi B,Opsi C,Opsi D,Opsi E,Kunci Jawaban,Pembahasan\n"
            . "1,matrix_tf,\"Cek pernyataan berikut\",\"Pernyataan 1\",\"Pernyataan 2\",,,,\"Benar,Salah\",\"Pembahasan tabel\"\n"
            . "2,PGK,\"Pilih yang prima\",\"2\",\"4\",\"5\",,,\"A,C\",\"2 dan 5 prima\"\n");
        $csvFile = new \Illuminate\Http\UploadedFile($csvPath, 'soal_tipe.csv', 'text/csv', null, true);

        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];
        $impRes = $this->withSession($adminSession)->post('/admin/packages/pkg_utbk_2026/import-excel', [
            'excel_file' => $csvFile,
            'ai_refine' => '0',
        ]);
        $impRes->assertRedirect('/admin/packages/pkg_utbk_2026/questions');
        @unlink($csvPath);

        $savedQs = collect(TryoutDataStore::read()['questions'])->where('package_id', 'pkg_utbk_2026')->values();
        $matrixSaved = $savedQs->firstWhere('text', 'Cek pernyataan berikut');
        $mcmaSaved = $savedQs->firstWhere('text', 'Pilih yang prima');
        $this->assertEquals('matrix_tf', $matrixSaved['type']);
        $this->assertEquals(['0' => 'Benar', '1' => 'Salah'], $matrixSaved['correct_answer']);
        $this->assertEquals('mcma', $mcmaSaved['type']);
        $this->assertEquals(['A', 'C'], $mcmaSaved['correct_answer']);

        // 4. savePdfQuestions preserves sparse matrix keys cleanly
        $saveSparse = $this->withSession($adminSession)->post('/admin/packages/pkg_utbk_2026/pdf/save', [
            'questions' => [[
                'type' => 'matrix_tf',
                'text' => 'Uji indeks sparse matrix',
                'matrix_statements' => [0 => 'Baris satu', 2 => 'Baris tiga'],
                'correct_matrix' => [0 => 'Salah', 2 => 'Benar'],
                'explanation' => 'Ok.',
            ]],
        ]);
        $saveSparse->assertRedirect('/admin/packages/pkg_utbk_2026/questions');
        $sparseQ = collect(TryoutDataStore::read()['questions'])->last();
        $this->assertEquals('matrix_tf', $sparseQ['type']);
        $this->assertEquals(['Baris satu', 'Baris tiga'], $sparseQ['statements']);
        $this->assertEquals(['0' => 'Salah', '1' => 'Benar'], $sparseQ['correct_answer']);
    }

    public function test_smart_ai_skips_unnecessary_calls_and_filters_non_question_noise(): void
    {
        \App\Services\AiQuestionService::saveApiKey('AQ.TestSmartSkipKey');
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];

        // 1. Clean Word (.docx) & clean CSV -> ZERO Gemini HTTP calls
        \Illuminate\Support\Facades\Http::fake();

        $docxPath = tempnam(sys_get_temp_dir(), 'clean_docx_') . '.docx';
        $zip = new \ZipArchive();
        $zip->open($docxPath, \ZipArchive::CREATE);
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?>
            <w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
                <w:body>
                    <w:p><w:r><w:t>1. Ibu kota Provinsi Jawa Tengah adalah?</w:t></w:r></w:p>
                    <w:p><w:r><w:t>A. Bandung</w:t></w:r></w:p>
                    <w:p><w:r><w:t>B. Semarang</w:t></w:r></w:p>
                    <w:p><w:r><w:t>C. Surabaya</w:t></w:r></w:p>
                    <w:p><w:r><w:t>Kunci: B</w:t></w:r></w:p>
                    <w:p><w:r><w:t>Pembahasan: Ibu kota Provinsi Jawa Tengah secara administratif berada di Kota Semarang.</w:t></w:r></w:p>
                </w:body>
            </w:document>');
        $zip->close();

        $cleanWordFile = new \Illuminate\Http\UploadedFile($docxPath, 'clean_soal.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true);
        $wordRes = $this->withSession($adminSession)->post('/admin/packages/pkg_utbk_2026/word/parse', [
            'word_file' => $cleanWordFile,
            'ai_refine' => '1',
        ]);
        $wordRes->assertStatus(200);
        $wordRes->assertSee('Word (.docx)');
        $wordRes->assertDontSee('Word via AI Gemini');
        @unlink($docxPath);

        $csvPath = tempnam(sys_get_temp_dir(), 'cleancsv_') . '.csv';
        file_put_contents($csvPath, "No,Tipe Soal,Pertanyaan,Opsi A,Opsi B,Opsi C,Kunci Jawaban,Pembahasan\n"
            . "1,PG,\"Hasil dari 20 + 30 adalah?\",\"40\",\"50\",\"60\",\"B\",\"Penjumlahan dasar 20 ditambah 30 menghasilkan nilai 50.\"\n");
        $cleanCsvFile = new \Illuminate\Http\UploadedFile($csvPath, 'clean.csv', 'text/csv', null, true);
        $csvRes = $this->withSession($adminSession)->post('/admin/packages/pkg_utbk_2026/import-excel', [
            'excel_file' => $cleanCsvFile,
            'ai_refine' => '1',
        ]);
        $csvRes->assertRedirect('/admin/packages/pkg_utbk_2026/questions');
        @unlink($csvPath);

        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_selective_ai_refinement_and_non_question_noise_filter(): void
    {
        \App\Services\AiQuestionService::saveApiKey('AQ.TestSelectiveNoiseKey');
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];

        \Illuminate\Support\Facades\Http::fake([
            'generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::sequence()
                ->push([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'text' => json_encode([
                                    'questions' => [[
                                        'index' => 1,
                                        'text' => 'Hasil 3 x 7 adalah?',
                                        'options' => ['A' => '21', 'B' => '24'],
                                        'explanation' => 'Perkalian 3 dikali 7 sama dengan 21.',
                                    ]],
                                ]),
                            ]],
                        ],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'text' => json_encode([
                                    'questions' => [
                                        ['number' => 1, 'type' => 'pg', 'text' => 'DAFTAR ISI', 'options' => []],
                                        ['number' => 2, 'type' => 'pg', 'text' => 'PETUNJUK UMUM PENGERJAAN SOAL', 'options' => []],
                                        ['number' => 3, 'type' => 'pg', 'text' => 'Berapakah 5 + 5?', 'options' => ['A' => '8', 'B' => '10'], 'correct_answer' => 'B', 'explanation' => '5 + 5 = 10.'],
                                    ],
                                ]),
                            ]],
                        ],
                    ]],
                ], 200),
        ]);

        // Selective refinement: only question index 1 (generic explanation) goes to AI
        $selRes = $this->withSession($adminSession)->postJson('/admin/packages/pkg_utbk_2026/pdf/ai-refine', [
            'questions' => [
                [
                    'type' => 'pg',
                    'text' => 'Ibu kota Indonesia saat ini?',
                    'options' => ['A' => 'Jakarta', 'B' => 'Medan'],
                    'correct_answer' => 'A',
                    'explanation' => 'Pembahasan sudah lengkap dan jelas sekali tentang Jakarta.',
                ],
                [
                    'type' => 'pg',
                    'text' => 'Hasil 3 x 7 adalah?',
                    'options' => ['A' => '21', 'B' => '24'],
                    'correct_answer' => 'A',
                    'explanation' => 'Pembahasan belum tersedia.',
                ],
            ],
        ]);
        $selRes->assertStatus(200);
        $selJson = $selRes->json();
        $this->assertTrue($selJson['used_ai']);
        $this->assertEquals('Perkalian 3 dikali 7 sama dengan 21.', $selJson['questions'][1]['explanation']);

        // Noise filter drops cover / TOC / instructions
        $extRes = \App\Services\AiQuestionService::extractQuestionsFromTextWithAi('Cover dan soal nomor 3');
        $this->assertTrue($extRes['success']);
        $this->assertCount(1, $extRes['questions']);
        $this->assertEquals('Berapakah 5 + 5?', $extRes['questions'][0]['text']);
        \Illuminate\Support\Facades\Http::assertSentCount(2);
    }

    public function test_chunked_overlapping_and_multi_section_questions_always_sort_in_exact_order(): void
    {
        \App\Services\AiQuestionService::saveApiKey('AQ.TestStrictOrderingKey');

        // Case 1: Single 10-question exam returned out-of-order, with cross-page split duplicate #6 (<60% text match, shared options)
        // plus chunk resetting #10's JSON number to 1 even though text starts with "10. ", and recovery #3,#7 appended at the end.
        $pass1 = [
            'last_question_number' => 10,
            'questions' => [
                ['number' => 2, 'page' => 1, 'type' => 'pg', 'text' => 'Dua: hasil 1+1?', 'options' => ['A' => '2', 'B' => '3'], 'correct_answer' => 'A'],
                ['number' => 1, 'page' => 1, 'type' => 'pg', 'text' => 'Satu: hasil 1+0?', 'options' => ['A' => '1', 'B' => '2'], 'correct_answer' => 'A'],
                ['number' => 6, 'page' => 1, 'type' => 'pg', 'text' => 'Toko roti menjual paket cupcake manis dan lezat seharga', 'options' => ['A' => 'Rp 106.000', 'B' => 'Rp 114.000', 'C' => 'Rp 116.000'], 'correct_answer' => 'A'],
                ['number' => 4, 'page' => 1, 'type' => 'pg', 'text' => 'Empat: hasil 2+2?', 'options' => ['A' => '4', 'B' => '5'], 'correct_answer' => 'A'],
                ['number' => 6, 'page' => 2, 'type' => 'pg', 'text' => 'Berapakah total harga yang harus dibayar pemilih untuk tambahan vanila?', 'options' => ['A' => 'Rp 106.000', 'B' => 'Rp 114.000', 'C' => 'Rp 116.000'], 'correct_answer' => 'A'],
                ['number' => 5, 'page' => 1, 'type' => 'pg', 'text' => 'Lima: hasil 2+3?', 'options' => ['A' => '5', 'B' => '6'], 'correct_answer' => 'A'],
                ['number' => 9, 'page' => 2, 'type' => 'pg', 'text' => 'Sembilan: hasil 4+5?', 'options' => ['A' => '9', 'B' => '10'], 'correct_answer' => 'A'],
                ['number' => 8, 'page' => 2, 'type' => 'pg', 'text' => 'Delapan: hasil 4+4?', 'options' => ['A' => '8', 'B' => '9'], 'correct_answer' => 'A'],
                ['number' => 1, 'page' => 2, 'type' => 'pg', 'text' => '10. Sepuluh: hasil 5+5?', 'options' => ['A' => '10', 'B' => '11'], 'correct_answer' => 'A'],
            ],
        ];
        $pass2 = [
            'questions' => [
                ['number' => 7, 'page' => 2, 'type' => 'pg', 'text' => 'Tujuh: hasil 3+4?', 'options' => ['A' => '7', 'B' => '8'], 'correct_answer' => 'A'],
                ['number' => 3, 'page' => 1, 'type' => 'pg', 'text' => 'Tiga: hasil 1+2?', 'options' => ['A' => '3', 'B' => '4'], 'correct_answer' => 'A'],
            ],
        ];

        // Case 2: Multi-section restarted numbering with Page 1 #2 and #5 out of order relative to Section 2 on Page 3
        $multiSecScrambled = [
            'last_question_number' => 5,
            'questions' => [
                ['number' => 1, 'page' => 3, 'type' => 'pg', 'text' => 'Subtes B nomor 1: sejarah kemerdekaan?', 'options' => ['A' => '1945', 'B' => '1950'], 'correct_answer' => 'A'],
                ['number' => 4, 'page' => 1, 'type' => 'pg', 'text' => 'Subtes A nomor 4: aritmatika dasar?', 'options' => ['A' => '4', 'B' => '5'], 'correct_answer' => 'A'],
                ['number' => 1, 'page' => 1, 'type' => 'pg', 'text' => 'Subtes A nomor 1: himpunan bilangan?', 'options' => ['A' => '1', 'B' => '2'], 'correct_answer' => 'A'],
                ['number' => 3, 'page' => 3, 'type' => 'pg', 'text' => 'Subtes B nomor 3: geografi nusantara?', 'options' => ['A' => 'Jawa', 'B' => 'Bali'], 'correct_answer' => 'A'],
                ['number' => 2, 'page' => 3, 'type' => 'pg', 'text' => 'Subtes B nomor 2: ekonomi mikro?', 'options' => ['A' => 'Permintaan', 'B' => 'Harga'], 'correct_answer' => 'A'],
                ['number' => 3, 'page' => 1, 'type' => 'pg', 'text' => 'Subtes A nomor 3: logaritma dasar?', 'options' => ['A' => '3', 'B' => '4'], 'correct_answer' => 'A'],
                ['number' => 2, 'page' => 1, 'type' => 'pg', 'text' => 'Subtes A nomor 2: pertidaksamaan linear?', 'options' => ['A' => '2', 'B' => '3'], 'correct_answer' => 'A'],
                ['number' => 4, 'page' => 3, 'type' => 'pg', 'text' => 'Subtes B nomor 4: sosiologi masyarakat?', 'options' => ['A' => 'Norma', 'B' => 'Nilai'], 'correct_answer' => 'A'],
                ['number' => 5, 'page' => 1, 'type' => 'pg', 'text' => 'Subtes A nomor 5: fungsi kuadrat?', 'options' => ['A' => '5', 'B' => '6'], 'correct_answer' => 'A'],
                ['number' => 5, 'page' => 3, 'type' => 'pg', 'text' => 'Subtes B nomor 5: bahasa baku?', 'options' => ['A' => 'Efektif', 'B' => 'Lugas'], 'correct_answer' => 'A'],
            ],
        ];

        \Illuminate\Support\Facades\Http::fake([
            'generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::sequence()
                ->push(['candidates' => [['content' => ['parts' => [['text' => json_encode($pass1)]]]]]], 200)
                ->push(['candidates' => [['content' => ['parts' => [['text' => json_encode($pass2)]]]]]], 200)
                ->push(['candidates' => [['content' => ['parts' => [['text' => json_encode($multiSecScrambled)]]]]]], 200),
        ]);

        $raw10 = implode("\n", array_map(fn($n) => "{$n}. Pertanyaan nomor {$n}", range(1, 10)));
        $res1 = \App\Services\AiQuestionService::extractQuestionsFromTextWithAi($raw10);
        $this->assertTrue($res1['success']);
        $this->assertCount(10, $res1['questions']);
        $this->assertEquals(range(1, 10), array_column($res1['questions'], 'number'));
        $this->assertStringContainsString('Sepuluh:', $res1['questions'][9]['text']);

        $res2 = \App\Services\AiQuestionService::extractQuestionsFromTextWithAi('Dua subtes acak halaman 1 dan 3');
        $this->assertTrue($res2['success']);
        $this->assertCount(10, $res2['questions']);
        $this->assertEquals([1, 2, 3, 4, 5, 1, 2, 3, 4, 5], array_column($res2['questions'], 'number'));
        $this->assertStringContainsString('Subtes A nomor 1', $res2['questions'][0]['text']);
        $this->assertStringContainsString('Subtes B nomor 1', $res2['questions'][5]['text']);
    }

    public function test_multi_round_30_question_recovery_and_multisheet_excel(): void
    {
        \App\Services\AiQuestionService::saveApiKey('AQ.TestMultiRound30Key');

        // 1. Two-round recovery: Pass 1 returns 1..19 (+ 1 short real TF question),
        // Recovery Round 1 gets 20..26, Recovery Round 2 gets 27..30 -> must return all 30!
        $makeItems = function (int $from, int $to): array {
            $out = [];
            for ($n = $from; $n <= $to; $n++) {
                if ($n === 3) {
                    $out[] = [
                        'number' => 3,
                        'type' => 'tf',
                        'text' => 'Bumi mengelilingi matahari.',
                        'correct_answer' => 'Benar',
                        'explanation' => 'Fakta astronomi.',
                    ];
                } else {
                    $out[] = [
                        'number' => $n,
                        'type' => 'pg',
                        'text' => "Soal uji lengkap nomor {$n} dari 30?",
                        'options' => ['A' => '10', 'B' => '20'],
                        'correct_answer' => 'A',
                        'explanation' => "Penjelasan lengkap soal nomor {$n} ini sudah sangat jelas dan memadai.",
                    ];
                }
            }
            return $out;
        };

        $raw30Text = implode("\n", array_map(fn($n) => "{$n}.Soal uji nomor {$n} A. 10 B. 20", range(1, 30)));

        // Test batch chunking across 4 waves + missing tail recovery:
        // Chunks: 0 (1..10), 1 (10..19), 2 (20..26), 3 ([] -> retried or recovered) -> Recovery gets 27..30 -> all 30!
        \Illuminate\Support\Facades\Http::fake([
            'generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::sequence()
                ->push(['candidates' => [['content' => ['parts' => [['text' => json_encode(['last_question_number' => 10, 'questions' => $makeItems(1, 10)])]]]]]], 200)
                ->push(['candidates' => [['content' => ['parts' => [['text' => json_encode(['last_question_number' => 19, 'questions' => $makeItems(10, 19)])]]]]]], 200)
                ->push(['candidates' => [['content' => ['parts' => [['text' => json_encode(['last_question_number' => 26, 'questions' => $makeItems(20, 26)])]]]]]], 200)
                ->push(['candidates' => [['content' => ['parts' => [['text' => json_encode(['last_question_number' => 30, 'questions' => []])]]]]]], 200)
                ->push(['candidates' => [['content' => ['parts' => [['text' => json_encode(['questions' => $makeItems(27, 30)])]]]]]], 200),
        ]);

        $res = \App\Services\AiQuestionService::extractQuestionsFromTextWithAi($raw30Text, 'PDF (.pdf)');
        $this->assertTrue($res['success']);
        $this->assertCount(30, $res['questions']);
        $this->assertEquals(range(1, 30), array_column($res['questions'], 'number'));
        $this->assertEquals('tf', $res['questions'][2]['type']);
        $this->assertEquals('Bumi mengelilingi matahari.', $res['questions'][2]['text']);

        // 2. Multi-sheet Excel (.xlsx) with 15 questions on Sheet1 + 15 questions on Sheet2 -> 30 imported
        $xlsxPath = tempnam(sys_get_temp_dir(), 'multi30_') . '.xlsx';
        $ss = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet1 = $ss->getActiveSheet();
        $sheet1->setTitle('Bagian 1');
        $headers = ['No', 'Tipe Soal', 'Pertanyaan', 'Opsi A', 'Opsi B', 'Kunci Jawaban', 'Pembahasan'];
        $sheet1->fromArray($headers, null, 'A1');
        for ($i = 1; $i <= 15; $i++) {
            $sheet1->fromArray([$i, 'PG', "Excel bagian 1 soal {$i}?", '10', '20', 'A', "Pembahasan lengkap soal {$i} bagian pertama."], null, 'A' . ($i + 1));
        }
        $sheet2 = $ss->createSheet();
        $sheet2->setTitle('Bagian 2');
        $sheet2->fromArray($headers, null, 'A1');
        for ($i = 16; $i <= 30; $i++) {
            $sheet2->fromArray([$i, 'PG', "Excel bagian 2 soal {$i}?", '10', '20', 'B', "Pembahasan lengkap soal {$i} bagian kedua."], null, 'A' . ($i - 14));
        }
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($ss))->save($xlsxPath);

        $beforeCount = collect(TryoutDataStore::read()['questions'])->where('package_id', 'pkg_utbk_2026')->count();
        $adminSession = ['admin_id' => 'usr_admin', 'admin_username' => 'admin'];
        $xlsxUpload = new \Illuminate\Http\UploadedFile($xlsxPath, '30_multisheet.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
        $impRes = $this->withSession($adminSession)->post('/admin/packages/pkg_utbk_2026/import-excel', [
            'excel_file' => $xlsxUpload,
            'ai_refine' => '1',
        ]);
        $impRes->assertRedirect('/admin/packages/pkg_utbk_2026/questions');
        @unlink($xlsxPath);

        $afterCount = collect(TryoutDataStore::read()['questions'])->where('package_id', 'pkg_utbk_2026')->count();
        $this->assertEquals(30, $afterCount - $beforeCount);
    }

    public function test_paket1_style_pdf_separates_pembahasan_pages_and_extracts_all_30_with_exact_keys(): void
    {
        \App\Services\AiQuestionService::saveApiKey('AQ.TestPaket1Key');

        // 1. Unit verification of trailing Pembahasan detector, parser, MCMA (2) dan (3) keys, & Matrix (A) Benar keys
        $pageTexts = [
            "BIMBINGAN BELAJAR CEMERLANG\nPAKET 1\n1. Soal satu?\nA. 1\nB. 2\n5. Paket bantuan",
            "BIMBINGAN BELAJAR CEMERLANG\n☐ Total berat 5.100 g\n☐ Berat biskuit 0,5 kg\n☐ Gula merah",
            "9. Kubus 12 m3",
            "14. Kotak 48 kubus satuan",
            "18. Misalkan p = 4 - 1/2",
            "24. Dina les melukis",
            "29. Anak usia 10-12 tahun\n30. Kebutuhan harian protein",
            "BIMBINGAN BELAJAR CEMERLANG\nPEMBAHASAN\n1. Kunci jawaban : B\n50% : 5 + 3 x 0,4 + 1/2 = 1 4/5\n3. Kunci jawaban : (A) Benar, (B) Benar, (C) Salah\nTotal jus mangga = 30 liter\n5. Kunci jawaban : (2) dan (3)\nTotal isi paket = 6300 g",
            "BIMBINGAN BELAJAR CEMERLANG\n14. Kunci jawaban : (1) dan (2)\nVolume kotak (1) dan (2) = 48 cm3\n29. Kunci jawaban : (2) dan (3)\nIkan tongkol 55 g, Kacang tanah 65 g",
        ];

        $detectedPage = \App\Services\AiQuestionService::detectTrailingAnswerKeyStartPage($pageTexts);
        $this->assertEquals(8, $detectedPage);

        $trailingKeys = \App\Services\AiQuestionService::parseTrailingAnswerKeysFromText($pageTexts[7] . "\n" . $pageTexts[8]);
        $this->assertEquals('B', $trailingKeys[1]['raw_key']);
        $this->assertEquals('(2) dan (3)', $trailingKeys[5]['raw_key']);
        $this->assertEquals('(1) dan (2)', $trailingKeys[14]['raw_key']);
        $this->assertStringContainsString('Total isi paket = 6300 g', $trailingKeys[5]['explanation']);

        // 2. Build a real 12-page PDF (Pages 1-7 Questions 1..30, Pages 8-12 PEMBAHASAN) to verify extractLargePdfInPageChunks
        $pdfPath = tempnam(sys_get_temp_dir(), 'paket1_12p_') . '.pdf';
        $pageLines = [
            1 => ['PAKET 1', '1. 50% : 5 = ... A. 1 B. 2', '2. Pulpen ... A. 1 B. 2', '3. Jus mangga', '4. Dadu', '5. Paket bantuan'],
            2 => ['☐ Total 5.100 g', '☐ Biskuit 0,5 kg', '☐ Gula merah', '6. Kantin', '7. Pohon', '8. Kebun'],
            3 => ['9. Akuarium', '10. Wonosobo', '11. Aldi', '12. Buah', '13. Pekebun'],
            4 => ['14. Kotak kubus', '15. Taman satwa', '16. Pita', '17. Pramuka'],
            5 => ['18. Nilai p-2q', '19. Pizza', '20. Keliling', '21. Buku tulis', '22. Lomba lari', '23. Belah ketupat'],
            6 => ['24. Dina melukis', '25. Parkir', '26. Motor', '27. Buku Sari', '28. Tebal buku'],
            7 => ['29. Protein 250g', '30. Lemak harian'],
            8 => ['PEMBAHASAN', '1. Kunci jawaban : B', '50% / 5 + 1.2 + 0.5 = 1.8', '3. Kunci jawaban : (A) Benar, (B) Benar, (C) Salah', 'Total jus mangga = 30 liter.', '5. Kunci jawaban : (2) dan (3)', 'Berat total = 6300 gram.'],
            9 => ['6. Kunci jawaban : (A) Salah, (B) Benar, (C) Benar', '100 siswa.', '8. Kunci jawaban : D', 'Luas 3,8 ha.'],
            10 => ['14. Kunci jawaban : (1) dan (2)', 'Volume kotak 48 cm3.'],
            11 => ['24. Kunci jawaban : C', 'Tiba pukul 10.20.', '29. Kunci jawaban : (2) dan (3)', 'Tongkol 55g dan kacang tanah 65g.'],
            12 => ['30. Kunci jawaban : (A) Benar, (B) Benar, (C) Salah', 'Protein lele 76g, lemak keju 64g, protein ayam 72g.'],
        ];
        // Generate minimal valid 12-page PDF
        $objs = [];
        $pageObjIds = [];
        $nextId = 4;
        for ($p = 1; $p <= 12; $p++) {
            $stream = "BT /F1 11 Tf 40 760 Td ";
            foreach ($pageLines[$p] as $lIdx => $txtLine) {
                $esc = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $txtLine);
                $stream .= ($lIdx === 0 ? '' : '0 -18 Td ') . "({$esc}) Tj ";
            }
            $stream .= "ET";
            $cId = $nextId++;
            $pId = $nextId++;
            $pageObjIds[] = $pId;
            $objs[$cId] = "<< /Length " . strlen($stream) . " >>\nstream\n{$stream}\nendstream";
            $objs[$pId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents {$cId} 0 R >>";
        }
        $kidsStr = implode(' ', array_map(fn($id) => "{$id} 0 R", $pageObjIds));
        $objs[1] = "<< /Type /Catalog /Pages 2 0 R >>";
        $objs[2] = "<< /Type /Pages /Kids [{$kidsStr}] /Count 12 >>";
        $objs[3] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>";
        ksort($objs);
        $pdfRaw = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objs as $id => $body) {
            $offsets[$id] = strlen($pdfRaw);
            $pdfRaw .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xrefPos = strlen($pdfRaw);
        $maxId = max(array_keys($objs));
        $pdfRaw .= "xref\n0 " . ($maxId + 1) . "\n0000000000 65535 f \n";
        for ($id = 1; $id <= $maxId; $id++) {
            $pdfRaw .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }
        $pdfRaw .= "trailer\n<< /Size " . ($maxId + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF";
        file_put_contents($pdfPath, $pdfRaw);

        // Build mock chunks ONLY for Pages 1-7 (3 chunks: 1-3, 3-5, 5-7 -> 30 questions total!)
        $makeRange = function (int $from, int $to): array {
            $out = [];
            for ($n = $from; $n <= $to; $n++) {
                if (in_array($n, [5, 14, 29], true)) {
                    $out[] = [
                        'number' => $n,
                        'page' => $n === 5 ? 2 : ($n === 14 ? 4 : 7),
                        'type' => 'mcma',
                        'text' => "Soal MCMA nomor {$n}?",
                        'options' => ['A' => 'Pilihan 1', 'B' => 'Pilihan 2', 'C' => 'Pilihan 3'],
                        'correct_answer' => ['A'], // purposely default before merging official trailingKeys!
                    ];
                } elseif (in_array($n, [3, 6, 7, 11, 13, 15, 26, 28, 30], true)) {
                    $out[] = [
                        'number' => $n,
                        'page' => $n <= 7 ? 2 : ($n <= 15 ? 4 : 7),
                        'type' => 'matrix_tf',
                        'text' => "Soal Matrix TF nomor {$n}:",
                        'statements' => ["Pernyataan {$n}A", "Pernyataan {$n}B", "Pernyataan {$n}C"],
                        'correct_answer' => ['0' => 'Benar', '1' => 'Benar', '2' => 'Benar'],
                    ];
                } else {
                    $out[] = [
                        'number' => $n,
                        'page' => (int) ceil($n / 4),
                        'type' => 'pg',
                        'text' => "Soal PG nomor {$n}?",
                        'options' => ['A' => '1', 'B' => '2', 'C' => '3', 'D' => '4'],
                        'correct_answer' => 'A',
                    ];
                }
            }
            return $out;
        };

        \Illuminate\Support\Facades\Http::fake([
            'generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::sequence()
                ->push(['candidates' => [['content' => ['parts' => [['text' => json_encode(['last_question_number' => 8, 'questions' => $makeRange(1, 8)])]]]]]], 200)
                ->push(['candidates' => [['content' => ['parts' => [['text' => json_encode(['last_question_number' => 17, 'questions' => $makeRange(9, 17)])]]]]]], 200)
                ->push(['candidates' => [['content' => ['parts' => [['text' => json_encode(['last_question_number' => 26, 'questions' => $makeRange(18, 26)])]]]]]], 200)
                ->push(['candidates' => [['content' => ['parts' => [['text' => json_encode(['last_question_number' => 30, 'questions' => $makeRange(24, 30)])]]]]]], 200),
        ]);

        $rawAll = implode("\n", array_map(fn($p) => implode("\n", $p), $pageLines));
        $extracted = \App\Services\AiQuestionService::extractQuestionsFromPdfWithAi($pdfPath, $rawAll, 'PAKET 1', []);
        @unlink($pdfPath);

        $this->assertTrue($extracted['success']);
        $this->assertCount(30, $extracted['questions']);
        $this->assertEquals(range(1, 30), array_column($extracted['questions'], 'number'));
        // Compact 4 chunks (Pages 1-2, 3-4, 5-6, 6-7), skipping Pages 8-12 PEMBAHASAN
        \Illuminate\Support\Facades\Http::assertSentCount(4);

        // Verify trailing official keys & Pembahasan merged accurately:
        $q3 = $extracted['questions'][2];
        $this->assertEquals('matrix_tf', $q3['type']);
        $this->assertEquals(['0' => 'Benar', '1' => 'Benar', '2' => 'Salah'], $q3['correct_answer']);
        $this->assertStringContainsString('Total jus mangga = 30 liter.', $q3['explanation']);

        $q5 = $extracted['questions'][4];
        $this->assertEquals('mcma', $q5['type']);
        $this->assertEquals(['B', 'C'], $q5['correct_answer']);
        $this->assertStringContainsString('Berat total = 6300 gram.', $q5['explanation']);

        $q14 = $extracted['questions'][13];
        $this->assertEquals('mcma', $q14['type']);
        $this->assertEquals(['A', 'B'], $q14['correct_answer']);

        $q30 = $extracted['questions'][29];
        $this->assertEquals('matrix_tf', $q30['type']);
        $this->assertEquals(['0' => 'Benar', '1' => 'Benar', '2' => 'Salah'], $q30['correct_answer']);

        // 3. Local PdfQuestionExtractor parses "No Pernyataan Benar Salah" tables cleanly AND failsafe guarantees 30/30 even if AI stopped at 26
        $paketStyleText = "3. Bu Sinta penjual jus mangga.\n"
            . "No Pernyataan Benar Salah\n"
            . "A. Pada hari itu Bu Sinta memproduksi 30 liter jus mangga. ◯ ◯\n"
            . "B. Setiap botol besar diisi jus mangga sebanyak 1 1/2 liter. ◯ ◯\n"
            . "C. Total jus mangga botol kecil 11 liter. ◯ ◯\n"
            . "PEMBAHASAN\n"
            . "3. Kunci jawaban : (A) Benar, (B) Benar, (C) Salah\n"
            . "Total jus mangga = 30 liter.\n";
        $parsedMatrixLocal = \App\Services\PdfQuestionExtractor::parseQuestionsStream($paketStyleText, 'pkg_utbk_2026');
        $this->assertCount(1, $parsedMatrixLocal);
        $this->assertEquals('matrix_tf', $parsedMatrixLocal[0]['type']);
        $this->assertCount(3, $parsedMatrixLocal[0]['statements']);
        $this->assertEquals(['0' => 'Benar', '1' => 'Benar', '2' => 'Salah'], $parsedMatrixLocal[0]['correct_answer']);
    }
}



