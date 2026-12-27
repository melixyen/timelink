/** 起訖站牌：短框與下方細條寫什麼（utils/stationMark.js）。不連網路 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { otherName, phrase, railFull, railTag, signCode, tagColor, tagSize } from '@/utils/stationMark'

const tag = (kind, word, system, lines, id, code) => railTag({ kind, word, system, code, lines, id })

test('捷運、輕軌：短框寫車站編號；細條寫營運單位與路線，放不下時營運單位寫代碼', () => {
  assert.deepEqual(tag('metro', '', '台北捷運', ['板南線'], 'BL12', 'TRTC'), { word: 'BL12', strips: ['台北捷運・板南線', 'TRTC・板南線', '板南線'] })
  assert.deepEqual(tag('lrt', '', '新北捷運', ['淡海輕軌'], 'V01', 'NTMC'), { word: 'V01', strips: ['新北捷運・淡海輕軌', 'NTMC・淡海輕軌', '淡海輕軌'] })
  assert.deepEqual(tag('metro', '', 'Taipei Metro', ['Bannan Line'], 'BL12', 'TRTC'), { word: 'BL12', strips: ['Taipei Metro・Bannan Line', 'TRTC・Bannan Line', 'Bannan Line'] })
})
test('台鐵、高鐵：短框寫是哪一家，不寫車站代碼；細條不重複短框的字', () => {
  assert.deepEqual(tag('tra', '台鐵', '台鐵', ['西部幹線'], '1000', 'TRA'), { word: '台鐵', strips: ['西部幹線'] })
  assert.deepEqual(tag('tra', '台鉄', '台鐵', ['西部幹線'], '1000'), { word: '台鉄', strips: ['西部幹線'] })
  assert.deepEqual(tag('thsr', '高鐵', '高鐵', ['台灣高鐵線'], '1000'), { word: '高鐵', strips: ['台灣高鐵線'] })
  assert.deepEqual(tag('tra', 'TRA', 'Taiwan Railway', ['Western Main Line'], '1000', 'TRA'), { word: 'TRA', strips: ['Taiwan Railway・Western Main Line', 'TRA・Western Main Line', 'Western Main Line'] })
  assert.deepEqual(tag('thsr', 'THSR', 'Taiwan High Speed Rail', ['Taiwan High Speed Rail'], '1000'), { word: 'THSR', strips: ['Taiwan High Speed Rail'] })
})
test('在兩條路線上：連代碼都放不下時先省營運單位（短框有），再省第二條', () => {
  assert.deepEqual(tag('tra', '台鐵', '台鐵', ['西部幹線', '東部幹線'], '0920').strips, ['西部幹線、東部幹線', '西部幹線'])
  assert.deepEqual(tag('tra', 'TRA', 'Taiwan Railway', ['Western Main Line', 'Eastern Main Line'], '0920', 'TRA').strips, ['Taiwan Railway・Western Main Line, Eastern Main Line', 'TRA・Western Main Line, Eastern Main Line', 'Western Main Line, Eastern Main Line', 'TRA・Western Main Line'])
})
test('路線還沒載入，或車站沒有路線：細條寫是哪一家，不留白', () => {
  assert.deepEqual(tag('metro', '', '台北捷運', [], 'BL12', 'TRTC'), { word: 'BL12', strips: ['台北捷運'] })
  assert.deepEqual(tag('tra', '台鐵', '台鐵', [], '5998'), { word: '台鐵', strips: ['台鐵'] })
  assert.deepEqual(tag('tra', 'TRA', 'Taiwan Railway', [], '5998'), { word: 'TRA', strips: ['Taiwan Railway'] })
})
test('公車、客運的短框是同一個顏色', () => {
  assert.equal(tagColor('intercity'), tagColor('city'))
  assert.notEqual(tagColor('tra'), tagColor('thsr'))
})
test('短框的字：三個中文字、四個半形字以內最大', () => {
  assert.deepEqual(['台鐵', 'BL12', 'THSR'].map(tagSize), [16, 16, 16])
  assert.deepEqual(['市内バス', '시내버스', 'Urbano', 'รถทัวร์'].map(tagSize), [14, 14, 14, 14])
  assert.deepEqual(['都市間バス', 'City Bus'].map(tagSize), [12, 12])
})
test('站名換行：只在詞與詞之間，括號裡的不拆開', () => {
  const lines = (s) => phrase(s).split('\u200b')
  assert.deepEqual(lines('台北車站(忠孝)').at(-1), '(忠孝)')
  assert.ok(lines('空港第1ターミナル駅').includes('ターミナル'))
  assert.ok(lines('台北101/世貿')[1].startsWith('101/') || lines('台北101/世貿').some((x) => x.endsWith('/')))
  assert.equal(phrase('台北車站(忠孝)').replaceAll('\u200b', ''), '台北車站(忠孝)')
  assert.equal(phrase('Taipei Main Station'), null)
  assert.deepEqual(lines('Wanzihnei(Dashun Dingshan)'), ['Wanzihnei', '(Dashun Dingshan)'])
})

test('台鐵、高鐵的名稱：全名沒有多說什麼就用短框的字', () => {
  assert.equal(railFull('台鐵', '台鉄'), '台鉄')
  assert.equal(railFull('高鐵', '高铁'), '高铁')
  assert.equal(railFull('Taiwan Railway', 'TRA'), 'Taiwan Railway')
  assert.equal(railFull('台湾高速鉄道', '高鉄'), '台湾高速鉄道')
})

test('車站清單：編號只寫車站標示上看得到的；站名後面是另一種寫法，一樣的不重複', () => {
  assert.deepEqual([['TRTC', 'BL12'], ['KLRT', 'C1'], ['TRA', '1000'], ['THSR', '1000']].map(([System, StationID]) => signCode({ System, StationID })), ['BL12', 'C1', '', ''])
  const name = { Zh_tw: '臺北車站', En: 'Taipei Main Station', Ja: '台北駅' }
  assert.deepEqual([name.Zh_tw, name.Ja, name.En].map((main) => otherName(name, main)), ['Taipei Main Station', 'Taipei Main Station', '台北車站'])
  assert.deepEqual([otherName({ Zh_tw: 'T1', En: 'T1' }, 'T1'), otherName({ Zh_tw: '南港' }, '南港'), otherName(undefined, '')], ['', '', ''])
})
