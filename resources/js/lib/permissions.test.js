import assert from 'node:assert/strict';
import test from 'node:test';
import { holds, inOrder, PERMISSION_GROUPS, PRESETS, permissionsFor, togglePermission } from './permissions.js';

const keys = PERMISSION_GROUPS.flatMap((group) => group.items.map((item) => item.key));

test('a ready-made set is complete: what one permission needs is in it', () => {
    for (const preset of PRESETS) {
        assert.deepEqual(preset.keys.filter((key) => !keys.includes(key)), [], preset.label);
        const whole = preset.keys.reduce((chosen, key) => togglePermission(chosen, key, true), []);
        assert.deepEqual(inOrder(preset.keys), whole, preset.label);
    }
});

test('taking away what others need takes those away too', () => {
    const all = togglePermission(togglePermission([], 'assets.passes', true), 'assets.prices', true);
    assert.deepEqual(all, ['assets.view', 'assets.passes', 'assets.prices']);
    assert.deepEqual(togglePermission(all, 'assets.view', false), []);
});

test('an admin holds everything but payroll and approving documents, which the owner gives', () => {
    const admin = { role: 'admin', permissions: ['payroll.view'] };
    assert.equal(holds(admin, 'assets.prices'), true);
    assert.equal(holds(admin, 'payroll.view'), true);
    assert.equal(holds(admin, 'payroll.approve'), false);
    assert.equal(holds(admin, 'employees.approve'), false);
    // It shows no salary, so it comes with the role.
    assert.equal(holds(admin, 'payroll.deductions'), true);
    assert.equal(holds({ role: 'member', permissions: ['assets.view'] }, 'assets.manage'), false);
    assert.equal(holds({ role: 'owner' }, 'payroll.approve'), true);
    assert.deepEqual(permissionsFor('admin', PRESETS.find((preset) => preset.value === 'storekeeper').keys), []);
});
