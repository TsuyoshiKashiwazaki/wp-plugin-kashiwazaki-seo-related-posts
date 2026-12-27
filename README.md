# Kashiwazaki SEO Related Posts

[![WordPress](https://img.shields.io/badge/WordPress-5.0%2B-blue.svg)](https://wordpress.org/)
[![PHP](https://img.shields.io/badge/PHP-7.4%2B-purple.svg)](https://php.net/)
[![License](https://img.shields.io/badge/License-GPL--2.0--or--later-green.svg)](https://www.gnu.org/licenses/gpl-2.0.html)
[![Version](https://img.shields.io/badge/Version-1.0.5-orange.svg)](https://github.com/TsuyoshiKashiwazaki/wp-plugin-kashiwazaki-seo-related-posts/releases)

AI分析・3階層設定・API統計・一括操作で大規模サイトの関連記事を効率管理。OpenAI Embeddings（意味の近さ）・GPT対応、投稿タイプ別キャッシュ管理、詳細な個別記事設定が可能なエンタープライズ級SEOプラグイン。

> エンタープライズ級の関連記事管理システム。3階層設定で柔軟な制御、API統計で完全監視。

## 主な機能

### 3階層設定システム
- **共通設定**: サイト全体の基本の設定
- **投稿タイプ別設定**: 投稿・固定ページ等タイプごとにカスタマイズ
- **個別記事設定**: 記事ごとに変えた項目だけが、その記事だけの値になる（8項目）

### API統計ダッシュボード
- 成功/失敗の回数を期間別に集計（24時間/1週間/1ヶ月/1年）
- 30日間の推移グラフで視覚的に確認
- API使用量を把握してコスト管理

### 一括操作機能
- 投稿タイプ別の「すべて有効化」「すべて無効化」
- 投稿タイプ別の「すべて現在の設定値を反映」（記事ごとの設定をまとめて消す）
- 新しい記事を最初から表示 ON にする投稿タイプの指定
- 投稿タイプ別・全体のキャッシュクリア

### キャッシュ管理
- 最大8760時間（365日）の有効期限設定
- 投稿タイプ一覧で、表示 ON の記事数・公開記事数・キャッシュのある記事数を表示
- 投稿タイプ別キャッシュクリア

### 表示機能
- リスト・グリッド・スライダー（ショートコードではカード・小さなリンクも選べる）
- 6色のカラーテーマ（ブルー・オレンジ・グリーン・パープル・レッド・ホワイト）
- レスポンシブスライダー（PC・タブレット・スマホ別設定）

### AI分析
- OpenAI Embeddings（既定は text-embedding-3-small）で記事の意味の近さを比べて関連記事を選ぶ
- 使える embedding モデルを OpenAI から自動取得（text-embedding-3-large や今後の新モデルにも対応）
- 「意味の近さ」「意味の近さ＋GPT（GPT モデルも OpenAI から自動取得）」「従来の方式」から選択
- APIキーは画面に表示せず、wp-config.php の定数でも設定可能
- AIなしでも類似度計算のみで動作可能

## クイックスタート

1. プラグインファイルを `/wp-content/plugins/wp-plugin-kashiwazaki-seo-related-posts/` にアップロード
2. WordPress管理画面の「プラグイン」で有効化
3. 「Kashiwazaki SEO Related Posts」→「AIのAPI設定」でOpenAI APIキーを設定し、「未作成の記事をまとめて作成」で記事のベクトルを作成
4. 「共通設定」で件数・表示形式・色・見出しなどを決めて保存
5. 「投稿タイプ別設定」で「編集画面に設定欄を出す」にチェックを入れて「表の設定を保存」を押し、「すべて有効化」で既存の記事を表示 ON に
6. 今後の記事も表示するなら、「新しい記事は最初から ON」にもチェック

今どこまで終わっているかは、「使い方」タブの「はじめての設定」で確かめられます。

詳しい使い方は [マニュアル](https://tsuyoshikashiwazaki.github.io/wp-plugin-kashiwazaki-seo-related-posts/) を参照してください。

## 使い方

### ショートコード
```
[kashiwazaki_related_posts]
```

書かなかった項目は、その記事に使う設定（記事ごと → 投稿タイプ別 → 共通）の値になります。

パラメータ例：
```
[kashiwazaki_related_posts max_posts="5" template="grid" filter_categories="1,2,3"]
```

### 自動挿入
「この記事で関連記事を表示する」が ON の記事に、設定した位置で自動で表示されます。

### 個別記事設定
編集画面の設定欄（ブロックエディターでは画面下の「メタボックス」の中）で、記事ごとに以下を設定できます。変えていない項目は、設定画面の値にいつも合わせます：
- 表示ON/OFF
- 表示する数
- 表示形式（リスト/グリッド/スライダー）
- 出す場所
- 選ぶ投稿タイプ
- 選ぶカテゴリ
- 色
- 見出し・見出しタグ

## 技術仕様

- **WordPress**: 5.0以上
- **PHP**: 7.4以上
- **ライセンス**: GPL-2.0-or-later
- **AI API**: OpenAI Embeddings / GPT（APIキー必要）

## 更新履歴

更新履歴は [CHANGELOG.md](CHANGELOG.md) を参照してください。

## ライセンス

GPL-2.0-or-later

## サポート・開発者

**開発者**: 柏崎剛 (Tsuyoshi Kashiwazaki)
**ウェブサイト**: https://www.tsuyoshikashiwazaki.jp/
**サポート**: プラグインに関するご質問や不具合報告は、開発者ウェブサイトまでお問い合わせください。

---

<div align="center">

**Keywords**: WordPress, Related Posts, AI, OpenAI, GPT, SEO, Cache, Analytics, Bulk Operations

Made with by [Tsuyoshi Kashiwazaki](https://github.com/TsuyoshiKashiwazaki)

</div>
