# Review kit: Japanese, Chinese and Korean text search

A task for a native speaker (or a very good reader) of Japanese, Chinese (simplified and traditional) or Korean. About 2 hours for one script, 1 hour if you
only check the pairs that differ from your expectation. No programming is needed: you read a table and mark each line.

Fuzzphony is a PostgreSQL search library. Its opt-in `cjk` analyzer makes text without spaces between words searchable. No native speaker has reviewed
its results yet, which is why the feature is marked experimental. Your review decides whether it is good enough for names, product titles and addresses,
and which of its known weaknesses matter in practice.

Tables in this kit are generated from the code by `tools/linkage/review-kit-export.php`; they show what the shipped version does today.

## What the analyzer does

1. **Fold.** Unicode NFKC (full-width Latin letters and digits, half-width katakana, compatibility forms) is applied, then hiragana becomes katakana
   (`りんご` = `リンゴ`). With `analyzer: cjk_zh` (Chinese) traditional Han characters also become simplified ones. Han characters are otherwise left as written;
   there is no kanji variant table (`髙` and `高` stay different) and no reading lookup (`山田` and `ヤマダ` stay different).
2. **Tokens.** Every run of Han, kana or Hangul characters becomes overlapping pairs of characters (bigrams), plus its last character on its own. `東京タワー`
   is stored as `東京 京タ タワ ワー ー`. A space between two Han or kana characters is removed first (`山田 太郎` = `山田太郎`); Hangul keeps its spaces.
3. **Query.** The query is cut the same way. A space in the query separates words, and every word must occur. The pairs of one word must follow each
   other in the stored text. A one-character word matches the start of any stored token.
4. **No word segmentation.** There is no dictionary, so a piece of a longer word matches too (`京都` is found inside `東京都`). This is the main known
   weakness; the review should tell us how much it hurts.
5. **Record linkage** (matching duplicate people or companies) with `fold: cjk` / `fold: cjk_zh` applies the same fold to both values and ignores spaces
   between characters (`김 철수` = `김철수`). Honorifics, readings and family-name order are not handled.

### Fold data

<!-- generated:cjk-fold -->
The Chinese fold maps 2848 traditional Han characters to one simplified character each (generated from ICU, `tools/gen-cjk-table.php`). The first 60 entries, in code point order, and every fifth entry after that up to 200 more, as a sample; the whole table is `src/Core/Text/TraditionalSimplified.php`.

| traditional | simplified | traditional | simplified | traditional | simplified | traditional | simplified |
|---|---|---|---|---|---|---|---|
| 㠏 | 㟆 | 㩜 | 㨫 | 䊷 | 䌶 | 䋙 | 䌺 |
| 䋻 | 䌾 | 䝼 | 䞍 | 䬗 | 扬 | 䯀 | 䯅 |
| 䰾 | 鲃 | 䱽 | 䲝 | 䲁 | 鳚 | 䶧 | 咬 |
| 丟 | 丢 | 並 | 并 | 乾 | 干 | 亂 | 乱 |
| 亙 | 亘 | 亞 | 亚 | 佇 | 伫 | 佈 | 布 |
| 佔 | 占 | 併 | 并 | 來 | 来 | 侖 | 仑 |
| 侶 | 侣 | 侷 | 局 | 俁 | 俣 | 係 | 系 |
| 俔 | 伣 | 俠 | 侠 | 俬 | 私 | 倀 | 伥 |
| 倆 | 俩 | 倈 | 俫 | 倉 | 仓 | 個 | 个 |
| 們 | 们 | 倖 | 幸 | 倣 | 仿 | 倫 | 伦 |
| 偉 | 伟 | 側 | 侧 | 偵 | 侦 | 偽 | 伪 |
| 傑 | 杰 | 傖 | 伧 | 傘 | 伞 | 備 | 备 |
| 傢 | 家 | 傭 | 佣 | 傯 | 偬 | 傳 | 传 |
| 傴 | 伛 | 債 | 债 | 傷 | 伤 | 傾 | 倾 |
| 僂 | 偻 | 僅 | 仅 | 僇 | 戮 | 僉 | 佥 |
| 僑 | 侨 | 僱 | 雇 | 儈 | 侩 | 儘 | 尽 |
| 儸 | 㑩 | 兌 | 兑 | 冊 | 册 | 凱 | 凯 |
| 剋 | 克 | 剮 | 剐 | 劇 | 剧 | 劏 | 㓥 |
| 勗 | 勖 | 勢 | 势 | 勸 | 劝 | 區 | 区 |
| 厠 | 厕 | 叄 | 叁 | 吶 | 呐 | 唄 | 呗 |
| 啞 | 哑 | 喨 | 亮 | 喲 | 哟 | 嗚 | 呜 |
| 嘔 | 呕 | 嘮 | 唠 | 嘽 | 啴 | 噥 | 哝 |
| 噸 | 吨 | 嚐 | 尝 | 嚨 | 咙 | 嚶 | 嘤 |
| 囈 | 呓 | 囪 | 囱 | 圓 | 圆 | 埰 | 采 |
| 堝 | 埚 | 塋 | 茔 | 塢 | 坞 | 墜 | 坠 |
| 壇 | 坛 | 壙 | 圹 | 壠 | 垅 | 壼 | 壸 |
| 夾 | 夹 | 奬 | 奖 | 姍 | 姗 | 婦 | 妇 |
| 媽 | 妈 | 嫿 | 婳 | 嬙 | 嫱 | 嬰 | 婴 |
| 學 | 学 | 寧 | 宁 | 寶 | 宝 | 對 | 对 |
| 屓 | 屃 | 屬 | 属 | 崍 | 崃 | 崬 | 岽 |
| 嶔 | 嵚 | 嶮 | 崄 | 巋 | 岿 | 帥 | 帅 |
| 幃 | 帏 | 幫 | 帮 | 廁 | 厕 | 廝 | 厮 |
| 廣 | 广 | 弒 | 弑 | 彆 | 别 | 彞 | 彝 |
| 從 | 从 | 徹 | 彻 | 悳 | 德 | 惱 | 恼 |
| 愨 | 悫 | 慇 | 殷 | 慟 | 恸 | 慮 | 虑 |
| 憂 | 忧 | 憚 | 惮 | 憶 | 忆 | 懍 | 懔 |
| 懮 | 忧 | 懺 | 忏 | 戔 | 戋 | 戲 | 戏 |
| 捨 | 舍 | 掗 | 挜 | 揚 | 扬 | 搖 | 摇 |
| 搵 | 揾 | 摜 | 掼 | 摺 | 折 | 撓 | 挠 |
| 撣 | 掸 | 撻 | 挞 | 擇 | 择 | 據 | 据 |
| 擰 | 拧 | 擺 | 摆 | 攆 | 撵 | 攛 | 撺 |
| 攤 | 摊 | 敵 | 敌 | 斬 | 斩 | 晉 | 晋 |
| 暢 | 畅 | 曇 | 昙 | 曨 | 昽 | 東 | 东 |
| 梘 | 枧 | 棖 | 枨 | 棶 | 梾 | 業 | 业 |
| 榲 | 榅 | 槖 | 橐 | 樁 | 桩 | 標 | 标 |
| 樺 | 桦 | 橫 | 横 | 檝 | 楫 | 檯 | 台 |
| 櫓 | 橹 | 櫟 | 栎 | 櫫 | 橥 | 櫺 | 棂 |
| 欒 | 栾 | 歎 | 叹 | 歲 | 岁 | 殞 | 殒 |
| 殯 | 殡 | 毀 | 毁 | 氈 | 毡 | 氳 | 氲 |
| 決 | 决 | 洩 | 泄 | 淒 | 凄 | 淵 | 渊 |
| 渦 | 涡 | 湧 | 涌 | 溫 | 温 | 滎 | 荥 |
| 滸 | 浒 | 漚 | 沤 | 漵 | 溆 | 潔 | 洁 |
| 潰 | 溃 | 澇 | 涝 | 澩 | 泶 | 濕 | 湿 |
| 濬 | 浚 | 濾 | 滤 | 瀋 | 沈 | 瀟 | 潇 |
| 瀰 | 弥 | 灑 | 洒 | 灣 | 湾 | 烏 | 乌 |
| 煙 | 烟 | 煱 | 㶽 | 熲 | 颎 | 燉 | 炖 |
| 營 | 营 | 燶 | 㶶 | 爍 | 烁 | 爺 | 爷 |
| 牘 | 牍 | 狀 | 状 | 猻 | 狲 | 獎 | 奖 |
| 獰 | 狞 | 獸 | 兽 | 現 | 现 | 瑣 | 琐 |
| 瑲 | 玱 | 環 | 环 | 瓚 | 瓒 | 畝 | 亩 |
| 疇 | 畴 | 痾 | 疴 | 瘞 | 瘗 | 瘺 | 瘘 |
| 癉 | 瘅 | 癢 | 痒 | 癬 | 癣 | 癲 | 癫 |
| 皸 | 皲 | 盡 | 尽 | 眞 | 真 | 睞 | 睐 |
| 瞞 | 瞒 | 矚 | 瞩 | 硤 | 硖 | 碸 | 砜 |
| 磣 | 碜 | 礎 | 础 | 礫 | 砾 | 祿 | 禄 |

Left out on purpose (valid simplified characters of their own): 俱, 著, 藉. Applied to every field with `analyzer: cjk_zh`; Japanese and Korean fields (`analyzer: cjk`) keep Han characters as written.

Kana fold (all analyzers): hiragana to katakana, U+3041-U+3096 to U+30A1-U+30F6 (`ぁ-ゖ` to `ァ-ヶ`) and U+309D-U+309E to U+30FD-U+30FE (`ゝ-ゞ` to `ヽ-ヾ`). Before that, Unicode NFKC (full-width Latin and digits, half-width katakana, compatibility forms).
<!-- /generated:cjk-fold -->

## The test pairs

Each pair is one query and one stored document text. Columns:

- **ideal**: what a user would want (a judgement by the maintainers, not a fact; you may disagree: that is part of the review).
- **engine**: what the current code answers. Where it differs from the ideal, the note says why.
- **stored tokens**: what is written into the index for the document.

<!-- generated:cjk-summary -->
| script | pairs | ideal match | ideal no match | engine agrees with the ideal | engine differs (listed in the table) |
|---|---|---|---|---|---|
| Japanese (kana and kanji) | 74 | 53 | 21 | 70 | 4 |
| Chinese (simplified and traditional) | 87 | 66 | 21 | 82 | 5 |
| Korean (hangul) | 74 | 55 | 19 | 65 | 9 |
<!-- /generated:cjk-summary -->

### Japanese (kana and kanji, `analyzer: cjk`)

<!-- generated:cjk-ja -->
| # | query | document | ideal | engine | stored tokens of the document | note |
|---|---|---|---|---|---|---|
| 1 | りんご | リンゴが好き | match | match | リン ンゴ ゴガ ガ好 好キ キ | hiragana and katakana are one word |
| 2 | リンゴ | りんごジュース | match | match | リン ンゴ ゴジ ジュ ュー ース ス |  |
| 3 | ﾘﾝｺﾞ | りんご | match | match | リン ンゴ ゴ | half-width katakana |
| 4 | ガラス | ガラス | match | match | ガラ ラス ス | decomposed voiced mark |
| 5 | ガラス | ｶﾞﾗｽ | match | match | ガラ ラス ス | half-width with voiced mark |
| 6 | ＵＳＢ | usbケーブル | match | match | usb ケー ーブ ブル ル | full-width Latin |
| 7 | ABC | ａｂｃ | match | match | abc |  |
| 8 | １２３ | 123 | match | match | 123 | full-width digits |
| 9 | カタカナ | ｶﾀｶﾅ | match | match | カタ タカ カナ ナ |  |
| 10 | ひらがな | ヒラガナ | match | match | ヒラ ラガ ガナ ナ |  |
| 11 | コーヒー | コーヒー豆 | match | match | コー ーヒ ヒー ー豆 豆 | prolonged sound mark |
| 12 | コーヒー | コヒー | no match | no match | コヒ ヒー ー | spelling without the mark is another string |
| 13 | ラーメン | らーめん屋 | match | match | ラー ーメ メン ン屋 屋 |  |
| 14 | ラーメン | ラメン | no match | no match | ラメ メン ン |  |
| 15 | カメラ | かめら | match | match | カメ メラ ラ |  |
| 16 | カメラ | カレラ | no match | no match | カレ レラ ラ | one kana differs |
| 17 | ガス | カス | no match | no match | カス ス | voiced and unvoiced are different words |
| 18 | シャツ | シヤツ | no match | no match | シヤ ヤツ ツ | small and large kana are different characters |
| 19 | サッカー | サッカー選手 | match | match | サッ ッカ カー ー選 選手 手 |  |
| 20 | 東京 | 東京タワー | match | match | 東京 京タ タワ ワー ー |  |
| 21 | 東京タワー | 東京 タワー の写真 | match | match | 東京 京タ タワ ワー ーノ ノ写 写真 真 | a space between Han/kana characters is dropped |
| 22 | 東京 タワー | 東京タワー | match | match | 東京 京タ タワ ワー ー | a space in the query splits it into two words, both must occur |
| 23 | 東京 | 大阪 | no match | no match | 大阪 阪 |  |
| 24 | 東京 | 京東 | no match | no match | 京東 東 | reversed order |
| 25 | 東京 | とうきょう | no match | no match | トウ ウキ キョ ョウ ウ | a kanji word and its kana reading are not folded (use synonyms) |
| 26 | りんご | 林檎 | no match | no match | 林檎 檎 | kanji and kana spelling are not folded (use synonyms) |
| 27 | 林檎 | りんご | no match | no match | リン ンゴ ゴ |  |
| 28 | 東京都 | 東京都庁 | match | match | 東京 京都 都庁 庁 |  |
| 29 | 京都 | 京都駅 | match | match | 京都 都駅 駅 |  |
| 30 | 京都 | 東京都 | no match | match | 東京 京都 都 | no segmentation: 京都 is a piece of 東京都 (known limit) |
| 31 | 京大 | 北京大学 | no match | match | 北京 京大 大学 学 | piece of two words (known limit) |
| 32 | 大学 | 京都大学 | match | match | 京都 都大 大学 学 |  |
| 33 | 語辞 | 国語辞典 | no match | match | 国語 語辞 辞典 典 | a pair across a word boundary (known limit) |
| 34 | 国語 | 国語辞典 | match | match | 国語 語辞 辞典 典 |  |
| 35 | 辞典 | 国語辞典 | match | match | 国語 語辞 辞典 典 |  |
| 36 | 都立 | 東京都立大学 | match | match | 東京 京都 都立 立大 大学 学 |  |
| 37 | 東京都立 | 東京都立大学 | match | match | 東京 京都 都立 立大 大学 学 |  |
| 38 | 日本語 | 日本語教室 | match | match | 日本 本語 語教 教室 室 |  |
| 39 | 学校 | 小学校 | match | match | 小学 学校 校 |  |
| 40 | 自動車 | 自動車工場 | match | match | 自動 動車 車工 工場 場 |  |
| 41 | 車 | 自動車 | match | match | 自動 動車 車 | one character matches the end of a word |
| 42 | 猫 | 黒猫 | match | match | 黒猫 猫 |  |
| 43 | 犬 | 子犬 | match | match | 子犬 犬 |  |
| 44 | 猫 | 犬 | no match | no match | 犬 |  |
| 45 | 桜 | 桜の花 | match | match | 桜ノ ノ花 花 |  |
| 46 | 国 | 国立博物館 | match | match | 国立 立博 博物 物館 館 |  |
| 47 | 電話 | 電話番号 | match | match | 電話 話番 番号 号 |  |
| 48 | 電話番号 | 電話 | no match | no match | 電話 話 | the document is shorter than the query |
| 49 | 山田 | 田山 | no match | no match | 田山 山 | family name reversed |
| 50 | 山田太郎 | 山田 太郎 | match | match | 山田 田太 太郎 郎 | name with and without a space |
| 51 | 山田 太郎 | 山田太郎さん | match | match | 山田 田太 太郎 郎サ サン ン |  |
| 52 | やまだ | ヤマダ電機 | match | match | ヤマ マダ ダ電 電機 機 |  |
| 53 | 人々 | 人々の暮らし | match | match | 人々 々ノ ノ暮 暮ラ ラシ シ |  |
| 54 | 時々 | 時時 | no match | no match | 時時 時 | the iteration mark is not expanded |
| 55 | 長い | 長い道 | match | match | 長イ イ道 道 |  |
| 56 | 食べ | 食べ物 | match | match | 食ベ ベ物 物 |  |
| 57 | 食べる | 食べ物 | no match | no match | 食ベ ベ物 物 | inflection is not handled (no stemming) |
| 58 | 飲む | 飲み物 | no match | no match | 飲ミ ミ物 物 |  |
| 59 | 寿司 | 寿司屋 | match | match | 寿司 司屋 屋 |  |
| 60 | 写真 | 写真集 | match | match | 写真 真集 集 |  |
| 61 | しゃしん | シャシン | match | match | シャ ャシ シン ン |  |
| 62 | ふりがな | フリガナ | match | match | フリ リガ ガナ ナ |  |
| 63 | Tokyo | 東京 Tokyo タワー | match | match | 東京 京 Tokyo タワ ワー ー | a Latin word inside Japanese text |
| 64 | tokyo | TOKYO駅 | match | match | TOKYO 駅 |  |
| 65 | 東京2020 | 東京2020オリンピック | match | match | 東京 京 2020 オリ リン ンピ ピッ ック ク |  |
| 66 | オリンピック | オリンピック2020 | match | match | オリ リン ンピ ピッ ック ク 2020 |  |
| 67 | 象 | ぞう | no match | no match | ゾウ ウ | kanji against reading |
| 68 | 大阪 | 大阪城公園 | match | match | 大阪 阪城 城公 公園 園 |  |
| 69 | 公園 | 大阪城公園 | match | match | 大阪 阪城 城公 公園 園 |  |
| 70 | 北海道 | 北海道大学 | match | match | 北海 海道 道大 大学 学 |  |
| 71 | 海道 | 北海道 | match | match | 北海 海道 道 | a piece of a place name (the last two characters) |
| 72 | アップル | アップルパイ | match | match | アッ ップ プル ルパ パイ イ |  |
| 73 | パイ | アップルパイ | match | match | アッ ップ プル ルパ パイ イ |  |
| 74 | ップ | アップル | no match | match | アッ ップ プル ル | a piece without meaning (known limit: it matches) |
<!-- /generated:cjk-ja -->

### Chinese (simplified and traditional, `analyzer: cjk_zh`)

<!-- generated:cjk-zh -->
| # | query | document | ideal | engine | stored tokens of the document | note |
|---|---|---|---|---|---|---|
| 1 | 学习汉语 | 學習漢語 | match | match | 学习 习汉 汉语 语 | simplified query, traditional text |
| 2 | 學習漢語 | 学习汉语 | match | match | 学习 习汉 汉语 语 | the other way round |
| 3 | 臺北 | 台北市 | match | match | 台北 北市 市 | documented example |
| 4 | 台湾 | 臺灣 | match | match | 台湾 湾 |  |
| 5 | 湾 | 臺灣 | match | match | 台湾 湾 |  |
| 6 | 头发 | 頭髮 | match | match | 头发 发 | hair |
| 7 | 发 | 頭髮 | match | match | 头发 发 |  |
| 8 | 发 | 發展 | no match | match | 发展 展 | the fold makes 髮 and 發 one character (known limit: it matches) |
| 9 | 头发 | 发展 | no match | no match | 发展 展 |  |
| 10 | 发展 | 發展 | match | match | 发展 展 |  |
| 11 | 发现 | 發現 | match | match | 发现 现 |  |
| 12 | 电脑 | 電腦 | match | match | 电脑 脑 |  |
| 13 | 电脑 | 计算机 | no match | no match | 计算 算机 机 | vocabulary differs between regions: not folded (use synonyms) |
| 14 | 软件 | 軟體 | no match | no match | 软体 体 | software: 件 against 體 (regional vocabulary) |
| 15 | 软体 | 軟體 | match | match | 软体 体 |  |
| 16 | 网络 | 網絡 | match | match | 网络 络 |  |
| 17 | 網路 | 网络 | no match | no match | 网络 络 | 路 against 络: regional vocabulary |
| 18 | 无线 | 無線網路 | match | match | 无线 线网 网路 路 |  |
| 19 | 手机 | 手機 | match | match | 手机 机 |  |
| 20 | 手机 | 移动电话 | no match | no match | 移动 动电 电话 话 |  |
| 21 | 电话 | 電話號碼 | match | match | 电话 话号 号码 码 |  |
| 22 | 号码 | 電話號碼 | match | match | 电话 话号 号码 码 |  |
| 23 | 中国 | 中國 | match | match | 中国 国 |  |
| 24 | 中國人 | 中国人民 | match | match | 中国 国人 人民 民 |  |
| 25 | 北京 | 北京大学 | match | match | 北京 京大 大学 学 |  |
| 26 | 京大 | 北京大学 | no match | match | 北京 京大 大学 学 | piece of two words (known limit) |
| 27 | 大学 | 北京大学 | match | match | 北京 京大 大学 学 |  |
| 28 | 上海 | 上海市 | match | match | 上海 海市 市 |  |
| 29 | 海上 | 上海 | no match | no match | 上海 海 | reversed |
| 30 | 你好 | 你好吗 | match | match | 你好 好吗 吗 |  |
| 31 | 你好嗎 | 你好吗 | match | match | 你好 好吗 吗 |  |
| 32 | 谢谢 | 謝謝 | match | match | 谢谢 谢 |  |
| 33 | 银行 | 銀行 | match | match | 银行 行 |  |
| 34 | 行 | 银行 | match | match | 银行 行 |  |
| 35 | 国家 | 國家 | match | match | 国家 家 |  |
| 36 | 书 | 書店 | match | match | 书店 店 |  |
| 37 | 买 | 買東西 | match | match | 买东 东西 西 |  |
| 38 | 马 | 馬路 | match | match | 马路 路 |  |
| 39 | 龙 | 龍 | match | match | 龙 |  |
| 40 | 鸟 | 鳥 | match | match | 鸟 |  |
| 41 | 学校 | 學校 | match | match | 学校 校 |  |
| 42 | 医院 | 醫院 | match | match | 医院 院 |  |
| 43 | 医生 | 醫生 | match | match | 医生 生 |  |
| 44 | 机场 | 機場 | match | match | 机场 场 |  |
| 45 | 飞机 | 飛機 | match | match | 飞机 机 |  |
| 46 | 火车 | 火車站 | match | match | 火车 车站 站 |  |
| 47 | 汽车 | 汽車 | match | match | 汽车 车 |  |
| 48 | 面 | 麵 | no match | match | 面 | face and noodles (麵 folds to 面; known limit: it matches) |
| 49 | 后 | 後 | no match | match | 后 | queen and after (後 folds to 后; known limit: it matches) |
| 50 | 皇后 | 皇後 | match | match | 皇后 后 |  |
| 51 | 里 | 裡面 | match | match | 里面 面 |  |
| 52 | 台 | 臺北 | match | match | 台北 北 |  |
| 53 | 著 | 着 | no match | no match | 着 | 著 is left out of the table on purpose |
| 54 | 具 | 俱 | no match | no match | 俱 | 俱 is left out of the table on purpose |
| 55 | 借 | 藉 | no match | no match | 藉 | 藉 is left out of the table on purpose |
| 56 | 张伟 | 張偉 | match | match | 张伟 伟 | a name |
| 57 | 王小明 | 王 小明 | match | match | 王小 小明 明 |  |
| 58 | 李 | 李明 | match | match | 李明 明 |  |
| 59 | 李明 | 明李 | no match | no match | 明李 李 |  |
| 60 | 北京烤鸭 | 北京烤鴨 | match | match | 北京 京烤 烤鸭 鸭 |  |
| 61 | 鸭 | 鴨 | match | match | 鸭 |  |
| 62 | 豆腐 | 麻婆豆腐 | match | match | 麻婆 婆豆 豆腐 腐 |  |
| 63 | 麻婆豆腐 | 豆腐 | no match | no match | 豆腐 腐 |  |
| 64 | 豆浆 | 豆漿 | match | match | 豆浆 浆 |  |
| 65 | 咖啡 | 咖啡厅 | match | match | 咖啡 啡厅 厅 |  |
| 66 | 咖啡廳 | 咖啡厅 | match | match | 咖啡 啡厅 厅 |  |
| 67 | 公司 | 公司 | match | match | 公司 司 |  |
| 68 | 司机 | 公司 | no match | no match | 公司 司 |  |
| 69 | 经理 | 經理 | match | match | 经理 理 |  |
| 70 | 总经理 | 總經理 | match | match | 总经 经理 理 |  |
| 71 | 总理 | 經理 | no match | no match | 经理 理 | prime minister against manager |
| 72 | 学生 | 學生 | match | match | 学生 生 |  |
| 73 | 生学 | 學生 | no match | no match | 学生 生 | reversed |
| 74 | 老师 | 老師 | match | match | 老师 师 |  |
| 75 | 时间 | 時間 | match | match | 时间 间 |  |
| 76 | 间 | 時間 | match | match | 时间 间 |  |
| 77 | 问题 | 問題 | match | match | 问题 题 |  |
| 78 | 题 | 問題 | match | match | 问题 题 |  |
| 79 | 语 | 漢語 | match | match | 汉语 语 |  |
| 80 | 汉 | 漢語 | match | match | 汉语 语 |  |
| 81 | 爱情 | 愛 | no match | no match | 爱 | document shorter than query |
| 82 | 爱 | 愛情 | match | match | 爱情 情 |  |
| 83 | 体育 | 體育 | match | match | 体育 育 |  |
| 84 | 东京 | 東京 | match | match | 东京 京 |  |
| 85 | 东京 | 京东 | no match | no match | 京东 东 |  |
| 86 | 干 | 乾 | match | match | 干 | dry; 干 also stands for 幹 (do): context is ignored |
| 87 | 干 | 幹部 | no match | match | 干部 部 | cadre: 幹 folds to 干 (known limit: it matches) |
<!-- /generated:cjk-zh -->

### Korean (hangul, `analyzer: cjk`)

<!-- generated:cjk-ko -->
| # | query | document | ideal | engine | stored tokens of the document | note |
|---|---|---|---|---|---|---|
| 1 | 서울 | 서울시청 | match | match | 서울 울시 시청 청 |  |
| 2 | 서울 | 서울에서 | match | match | 서울 울에 에서 서 | a particle is attached to the word |
| 3 | 서울시 | 서울시청 | match | match | 서울 울시 시청 청 |  |
| 4 | 시청 | 서울시청 | match | match | 서울 울시 시청 청 |  |
| 5 | 울시 | 서울시청 | no match | match | 서울 울시 시청 청 | piece of two words (known limit: it matches) |
| 6 | 한국어 | 한국어 수업 | match | match | 한국 국어 어 수업 업 |  |
| 7 | 한국 | 한국어 | match | match | 한국 국어 어 |  |
| 8 | 한국어 | 한국 | no match | no match | 한국 국 |  |
| 9 | 대한민국 | 대한민국 만세 | match | match | 대한 한민 민국 국 만세 세 |  |
| 10 | 민국 | 대한민국 | match | match | 대한 한민 민국 국 |  |
| 11 | 대한 | 대한민국 | match | match | 대한 한민 민국 국 |  |
| 12 | 한민 | 대한민국 | no match | match | 대한 한민 민국 국 | piece of two words (known limit: it matches) |
| 13 | 문법 | 한국어 문법 | match | match | 한국 국어 어 문법 법 |  |
| 14 | 문법을 | 한국어 문법 | no match | no match | 한국 국어 어 문법 법 | a query with a particle finds only text that has it |
| 15 | 문법 | 문법을 배우다 | match | match | 문법 법을 을 배우 우다 다 |  |
| 16 | 학교 | 학교에 | match | match | 학교 교에 에 |  |
| 17 | 학교 | 대학교 | match | match | 대학 학교 교 |  |
| 18 | 대학 | 대학교 | match | match | 대학 학교 교 |  |
| 19 | 김철수 | 김 철수 | match | no match | 김 철수 수 | name with and without a space: Hangul keeps spaces in search (the linkage fold drops them) |
| 20 | 김 철수 | 김철수 | match | match | 김철 철수 수 |  |
| 21 | 김철수 | 이영희 | no match | no match | 이영 영희 희 |  |
| 22 | 이영희 | 이영희 | match | match | 이영 영희 희 |  |
| 23 | 이영희 | 이 영희 | match | no match | 이 영희 희 | a name written with a space after the family name |
| 24 | 김치 | 김치찌개 | match | match | 김치 치찌 찌개 개 |  |
| 25 | 김치찌개 | 김치 | no match | no match | 김치 치 |  |
| 26 | 찌개 | 김치찌개 | match | match | 김치 치찌 찌개 개 |  |
| 27 | 비빔밥 | 돌솥비빔밥 | match | match | 돌솥 솥비 비빔 빔밥 밥 |  |
| 28 | 밥 | 비빔밥 | match | match | 비빔 빔밥 밥 |  |
| 29 | 불고기 | 불고기 | match | match | 불고 고기 기 |  |
| 30 | 고기 | 불고기 | match | match | 불고 고기 기 |  |
| 31 | 커피 | 커피숍 | match | match | 커피 피숍 숍 |  |
| 32 | 커피 | 카페 | no match | no match | 카페 페 |  |
| 33 | 컴퓨터 | 컴퓨터실 | match | match | 컴퓨 퓨터 터실 실 |  |
| 34 | 컴퓨터 | 콤퓨터 | no match | no match | 콤퓨 퓨터 터 |  |
| 35 | 서 | 서울 | match | match | 서울 울 | one syllable is a prefix |
| 36 | 부산 | 부산항 | match | match | 부산 산항 항 |  |
| 37 | 산 | 부산 | no match | match | 부산 산 | mountain against a city name (known limit: it matches) |
| 38 | 공항 | 인천공항 | match | match | 인천 천공 공항 항 |  |
| 39 | 인천공항 | 인천국제공항 | no match | no match | 인천 천국 국제 제공 공항 항 |  |
| 40 | 은행 | 은행에서 | match | match | 은행 행에 에서 서 | bank |
| 41 | 은행 | 은행나무 | no match | match | 은행 행나 나무 무 | ginkgo: same spelling, other word (known limit: it matches) |
| 42 | 사과 | 사과나무 | match | match | 사과 과나 나무 무 | apple tree |
| 43 | 사과 | 사과드립니다 | no match | match | 사과 과드 드립 립니 니다 다 | apology: same spelling, other word (known limit: it matches) |
| 44 | 한글 | 한글날 | match | match | 한글 글날 날 |  |
| 45 | 한글 | 한국 | no match | no match | 한국 국 |  |
| 46 | 가방 | 책가방 | match | match | 책가 가방 방 |  |
| 47 | 책 | 책상 | match | match | 책상 상 |  |
| 48 | 책상 | 책 | no match | no match | 책 |  |
| 49 | 학생 | 학생들 | match | match | 학생 생들 들 | plural suffix |
| 50 | 학생 | 학생증 | match | match | 학생 생증 증 |  |
| 51 | 선생님 | 선생님께 | match | match | 선생 생님 님께 께 |  |
| 52 | 선생 | 선생님 | match | match | 선생 생님 님 |  |
| 53 | 전화번호 | 전화 번호 | match | no match | 전화 화 번호 호 | compound written with a space (Hangul keeps spaces in search) |
| 54 | 전화 번호 | 전화번호 | match | match | 전화 화번 번호 호 |  |
| 55 | 서울역 | 서울 역 | match | no match | 서울 울 역 | same: a space splits the word |
| 56 | 서울 | 서울 역 | match | match | 서울 울 역 |  |
| 57 | 올림픽 | 서울올림픽 | match | match | 서울 울올 올림 림픽 픽 |  |
| 58 | 월드컵 | 월드컵 경기 | match | match | 월드 드컵 컵 경기 기 |  |
| 59 | 한국 | 韓國 | no match | no match | 韓國 國 | Hanja are not folded to Hangul |
| 60 | Seoul | 서울 Seoul | match | match | 서울 울 Seoul |  |
| 61 | KOREA | korea 한국 | match | match | korea 한국 국 |  |
| 62 | 지하철 | 지하철역 | match | match | 지하 하철 철역 역 |  |
| 63 | 지하철역 | 지하철 | no match | no match | 지하 하철 철 |  |
| 64 | 역 | 지하철역 | match | match | 지하 하철 철역 역 |  |
| 65 | 제주 | 제주도 | match | match | 제주 주도 도 |  |
| 66 | 제주도 | 제주 | no match | no match | 제주 주 |  |
| 67 | 안녕 | 안녕하세요 | match | match | 안녕 녕하 하세 세요 요 |  |
| 68 | 안녕히 | 안녕하세요 | no match | no match | 안녕 녕하 하세 세요 요 | other word form |
| 69 | 안녕하세요 | 안녕하세요 반갑습니다 | match | match | 안녕 녕하 하세 세요 요 반갑 갑습 습니 니다 다 |  |
| 70 | 사랑 | 사랑해 | match | match | 사랑 랑해 해 |  |
| 71 | 사랑해 | 사랑 | no match | no match | 사랑 랑 |  |
| 72 | 사랑 | 사랑하는 | match | match | 사랑 랑하 하는 는 |  |
| 73 | 하늘 | 하늘색 | match | match | 하늘 늘색 색 |  |
| 74 | 감사합니다 | 감사합니다! | match | match | 감사 사합 합니 니다 다 ! |  |
<!-- /generated:cjk-ko -->

## How to answer

Use the spreadsheet-friendly file [cjk-pairs.csv](cjk-pairs.csv) (UTF-8, one row per pair, same numbering as the tables: `ja-12`, `zh-7`, `ko-30`).
Fill in three columns and send the file back:

| column | values |
|---|---|
| `verdict` | `ok` (the engine answer is right for a real user), `wrong` (it should be the other answer), `unsure` |
| `why` | one line: what is wrong, or what you would expect instead. For `wrong`, a better pair or the correct word is welcome. |
| `severity` | only for `wrong`: `1` cosmetic, `2` annoying (a wrong result appears), `3` serious (the right result is missing or a name is joined with another person) |

Also useful, in a few free lines (a short note is enough):

1. Would you accept a hit like `京都` inside `東京都` (or `울시` inside `서울시청`) in a product or person search? Always, never, or depends?
2. Words you would expect to search that the pairs do not cover (kinds of text: company names, addresses, product titles).
3. Anything in the fold that looks wrong: a character folded that should not be, or one that is not.
4. For Chinese: regional vocabulary you would want folded (`软件` and `軟體`) and how much it matters.
5. For Korean: how you would search a compound written with and without a space (`전화번호` / `전화 번호`).

Send the CSV and notes to the maintainers by the channel you were given (an issue or pull request at the project repository is fine).

## What happens with your answers

- Every `wrong` row with severity 2 or 3 becomes a test pair in `tests/Integration/Cjk/` (search) or `tests/Unit/RecordLinkage/CjkFoldTest.php`
  (linkage fold), whether the fix is a code change, a documented limit, or a recommended synonym group.
- Fold corrections (a character that is not, or should not be, in the Chinese table) go to the exclusion list in `tools/gen-cjk-table.php`, and the table is regenerated.
- The pairs go into `tools/linkage/review-kit-pairs.php` with your verdict as the new "ideal", so the next version of this kit starts from your answers.
- `docs/languages.md` (section "What is not verified") is updated with what was reviewed, by which kind of reviewer (native speaker of which language, no
  names unless you ask), and the date. The feature keeps its experimental label until the severity 2 and 3 findings are handled.

## Contribution terms and credit

- Your answers (the CSV and your notes) are dedicated to the public domain under [CC0 1.0](https://creativecommons.org/publicdomain/zero/1.0/): you give up
  copyright claims so the pairs and verdicts can be used in tests and documentation of this MIT-licensed project and anywhere else. Send nothing you
  are not free to share, and no personal data.
- Credit is optional. If you want it, add one line at the end of your CSV in the `why` column of a row `credit`, for example `Credit: Jane Doe, native
  speaker of Japanese`, or `Credit: anonymous native speaker of Korean`. Without such a line you are not named anywhere.
