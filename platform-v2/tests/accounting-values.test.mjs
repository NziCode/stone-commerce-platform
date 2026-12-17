import { test } from 'node:test'
import assert from 'node:assert/strict'
import { date, fromMinor, money, toMinor } from '../packages/ui/values.js'

test('foreign currency round trips exactly beyond the safe integer range', () => {
  for (const currency of ['EUR', 'USD']) {
    assert.equal(toMinor('۹۰٬۰۷۱٬۹۹۲٬۵۴۷٬۴۰۹٫۹۳', currency), '9007199254740993')
    assert.equal(fromMinor('9007199254740993', currency), '90071992547409.93')
    assert.equal(money('-105', currency), '-۱٫۰۵')
    assert.equal(toMinor('0.5', currency), '50')
    assert.equal(toMinor('1.234', currency), '')
  }
})

test('rials are integers and date formatting uses Persian digits and slashes', () => {
  assert.equal(toMinor('۱٬۰۰۰', 'IRR'), '1000')
  assert.equal(toMinor('1.50', 'IRR'), '')
  assert.equal(money('150', 'IRR'), '۱۵۰')
  assert.equal(date('1405-01-03'), '۱۴۰۵/۰۱/۰۳')
})
