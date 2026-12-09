// Run with: node tests/attendance_dinas_flow_test.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../absen.php'), 'utf8');
const proof = new Blob(['proof'], { type: 'image/jpeg' });
const photo = new Blob(['capture'], { type: 'image/jpeg' });

function kiosk(checkResults) {
    const events = [];
    const elements = new Map(Object.entries({
        'global-id-karyawan': { value: '20261208001' },
        lokasi: { value: '-6.20,106.84' },
        'lokasi-pulang': { value: '-6.21,106.84' },
        'akurasi-lokasi': { value: '12' },
        'dinas-alasan-text': { value: 'Kunjungan klien' },
        'dinas-foto-bukti': { files: [proof] },
        'dinas-pulang-alasan-text': { value: 'Pulang dari lokasi klien' }
    }));
    const element = (id) => {
        if (!elements.has(id)) elements.set(id, { style: {}, innerHTML: '' });
        return elements.get(id);
    };
    const submit = [];
    const checks = [];
    const context = vm.createContext({
        FormData,
        attendanceCsrf: 'csrf',
        attendanceInProgress: false,
        argsAbsenPulangTerakhir: [],
        currentAbsenType: null,
        alasanPulangCepat: null,
        document: { getElementById: element },
        Swal: { fire() { events.push('warning'); } },
        async fetch(url, { body }) {
            assert.equal(url, 'proses_absen.php');
            assert.equal(body.get('cek_awal'), 'true');
            assert.equal(body.get('csrf_token'), 'csrf');
            for (const field of ['foto_bukti', 'foto_capture', 'verification_token']) {
                assert.equal(body.has(field), false);
            }
            assert.ok(checkResults.length, 'unexpected attendance check');
            const result = checkResults.shift();
            checks.push(body);
            events.push('check');
            return { status: 200, text: async () => (typeof result === 'string' ? result : JSON.stringify(result)) };
        },
        async mintaAlasanPulangCepat() {
            events.push('early-reason');
            context.alasanPulangCepat = 'Janji keluarga';
            return true;
        },
        async verifyFace() {
            events.push('scan');
            return { photo, token: 'face-receipt' };
        },
        async performSubmit(formData) {
            events.push('submit');
            submit.push(formData);
        }
    });
    vm.runInContext(source.slice(source.indexOf('function bukaModalDinasLuar()'),
        source.indexOf('function bukaModalPulangCepat()')), context);
    vm.runInContext(source.slice(source.indexOf('async function submitAbsen('),
        source.indexOf('let cancelActiveVerification')), context);
    return { context, events, element, submit, checks };
}

async function dinasFlow() {
    const proofInput = source.match(/<input\b[^>]*\bid="dinas-foto-bukti"[^>]*>/)?.[0];
    assert.ok(proofInput, 'Dinas Luar proof input exists');
    assert.doesNotMatch(proofInput, /\brequired\b/, 'the browser cannot focus the hidden proof input');
    const outside = { success: false, type: 'location_error', dinas_luar_available: true };
    const ready = { success: true, needs_face: true };
    const missingProof = kiosk([]);
    missingProof.element('dinas-foto-bukti').files = [];
    missingProof.context.bukaModalDinasLuar();
    await missingProof.context.submitDinasLuarForm();
    assert.deepEqual(missingProof.events, ['warning']);
    assert.equal(missingProof.element('modal-dinas-luar').style.display, 'flex');

    const masuk = kiosk([outside, ready]);
    await masuk.context.submitAbsen('Hadir');
    assert.deepEqual(masuk.events, ['check']);
    assert.equal(masuk.element('modal-dinas-luar').style.display, 'flex');
    await masuk.context.submitDinasLuarForm();
    assert.deepEqual(masuk.events, ['check', 'check', 'scan', 'submit']);
    assert.equal(masuk.submit[0].get('alasan'), 'Kunjungan klien');
    assert.equal(await masuk.submit[0].get('foto_bukti').text(), 'proof');
    assert.equal(masuk.submit[0].get('verification_token'), 'face-receipt');
    assert.equal(masuk.submit[0].get('foto_capture').name, 'masuk.jpg');

    const early = { success: false, type: 'alasan_pulang_cepat_required', jam_pulang_shift: '17:00' };
    const pulang = kiosk([outside, early, ready]);
    await pulang.context.submitAbsenPulang();
    assert.deepEqual(pulang.events, ['check']);
    assert.equal(pulang.element('modal-dinas-luar-pulang').style.display, 'flex');
    await pulang.context.submitDinasLuarPulangForm();
    assert.deepEqual(pulang.events, ['check', 'check', 'early-reason', 'check', 'scan', 'submit']);
    assert.equal(pulang.checks[2].get('alasan_pulang_cepat'), 'Janji keluarga');
    assert.equal(pulang.submit[0].get('alasan_pulang'), 'Pulang dari lokasi klien');
    assert.equal(pulang.submit[0].get('alasan_pulang_cepat'), 'Janji keluarga');
    assert.equal(pulang.submit[0].get('is_dinas_luar'), 'true');
    assert.equal(pulang.submit[0].get('foto_capture').name, 'pulang.jpg');

    const normal = kiosk([ready]);
    await Promise.all([normal.context.submitAbsenPulang(), normal.context.submitAbsenPulang()]);
    assert.deepEqual(normal.events, ['check', 'scan', 'submit']);
    assert.equal(normal.submit[0].has('cek_awal'), false);
    assert.equal(normal.submit[0].get('lokasi'), normal.checks[0].get('lokasi'));

    const noGps = kiosk([{ success: false, type: 'location_error', dinas_luar_available: false }]);
    await noGps.context.submitAbsenPulang();
    assert.deepEqual(noGps.events, ['check', 'warning']);
    assert.equal(noGps.element('modal-dinas-luar-pulang').style.display, undefined);
    const badServer = kiosk(['<html>502 Bad Gateway</html>']);
    await badServer.context.submitAbsenPulang();
    assert.deepEqual(badServer.events, ['check', 'warning']);
    assert.equal(badServer.context.attendanceInProgress, false);

    console.log('PASS: Dinas Luar details before one scan, early checkout reason, duplicate clicks, and GPS rejection.');
}

dinasFlow().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
