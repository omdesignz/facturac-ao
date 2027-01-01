import assert from 'node:assert/strict';
import test from 'node:test';
import { createArrivalDetector } from '../resources/js/lib/notification-arrivals.ts';

const notice = (id, second, read = false) => ({
    id,
    read,
    created_at: `2027-01-01T10:00:0${second}+01:00`,
});

test('opening a page seeds unread history silently and only a new unread event appears once', () => {
    const arrivals = createArrivalDetector();
    const old = notice('old', 1);
    const next = notice('new', 2);
    assert.deepEqual(arrivals('1:a', [old]), []);
    assert.deepEqual(arrivals('1:a', [next, old]), [next]);
    assert.deepEqual(arrivals('1:a', [next, old]), []);
    assert.deepEqual(arrivals('1:a', [notice('read', 3, true), next]), []);
    assert.deepEqual(arrivals('1:a', [old]), []);
    assert.deepEqual(arrivals('1:a', [next, old]), []);
});

test('an empty bell receives a burst in chronological order including same-second arrivals', () => {
    const arrivals = createArrivalDetector();
    assert.deepEqual(arrivals('1:a', []), []);
    const first = notice('a', 1);
    const second = notice('b', 2);
    const simultaneous = notice('c', 2);
    assert.deepEqual(arrivals('1:a', [second, first]), [first, second]);
    assert.deepEqual(arrivals('1:a', [second, simultaneous, first]), [
        simultaneous,
    ]);
    assert.deepEqual(arrivals('1:a', [second, simultaneous]), []);
});

test('clearing read rows, changing company and changing account never announce older entries', () => {
    const arrivals = createArrivalDetector();
    arrivals('1:a', [notice('read', 6, true)]);
    assert.deepEqual(arrivals('1:a', [notice('earlier', 1)]), []);
    assert.deepEqual(arrivals('1:b', [notice('private', 7)]), []);
    assert.deepEqual(arrivals('2:b', [notice('other', 8)]), []);
    assert.deepEqual(arrivals(null, []), []);
    assert.deepEqual(arrivals('2:b', [notice('login', 9)]), []);
});
