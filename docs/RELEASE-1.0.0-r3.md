# 销售中心 1.0.0 · PHP 语法兼容修订

销售中心按订单明细核算员工提成。月付和年付商品可设不同的提成比例与固定奖励，付款时记录适用规则，退款后按实际净额核算。支持按首购、复购、续费、升级分开设置提成，批量分配客户。请先停用同类销售插件，避免重复计提。
适用于智简魔方业务系统 V10 10.7.5 全新安装。已有同名插件请勿直接覆盖。

本次将四处 PHP 7.4 箭头函数改为 PHP 7.3 可解析的闭包。客户分配、列表筛选和提成规则保持不变。仅供全新安装。系统内版本为 1.0.0，已有站点请勿直接覆盖。

## 首次安装

下载 [six_distribution-1.0.0.zip](https://github.com/006IDC/zjmf-v10-distribution/releases/download/v1.0.0-r3/six_distribution-1.0.0.zip) 和 [SHA-256 校验文件](https://github.com/006IDC/zjmf-v10-distribution/releases/download/v1.0.0-r3/SHA256SUMS.txt)。校验后解压到 `public/plugins/`，保留包内目录层级。确认 `public/plugins/addon/six_distribution/SixDistribution.php` 存在。

适用于 V10 10.7.5。先停用官方销售管理。同一笔订单只用一套销售提成规则。

[安装及使用说明](https://github.com/006IDC/zjmf-v10-distribution/releases/download/v1.0.0-r3/INSTALLATION.md)
