<?php

namespace App\Libraries;

/**
 * Layanan Algoritma Apriori (Market Basket Analysis)
 * Disesuaikan dengan metode perhitungan 2 parameter pada Excel:
 * 1. Threshold Support
 * 2. Threshold Support x Confidence
 * (Tanpa Lift Ratio)
 */
class AprioriService
{
    private array $transactions = [];
    private array $itemNames = [];
    private array $itemCategories = [];
    private int $transactionCount = 0;

    /**
     * Menjalankan Algoritma Apriori 2 Parameter (Threshold Support & Threshold Support x Confidence).
     *
     * @param float $thresholdSupport           Skala desimal 0 - 1 (default 0.2)
     * @param float $thresholdSupportConfidence Skala desimal 0 - 1 (default 0.5)
     * @return array
     */
    public function run(float $thresholdSupport = 0.2, float $thresholdSupportConfidence = 0.5): array
    {
        $this->_loadData();

        if ($this->transactionCount === 0) {
            return [
                'status'                       => 'error',
                'message'                      => 'Data transaksi kosong.',
                'total_transaksi'              => 0,
                'threshold_support'            => $thresholdSupport,
                'threshold_support_confidence' => $thresholdSupportConfidence,
                'kombinasi_1'                  => [],
                'kombinasi_2'                  => [],
                'kombinasi_3'                  => [],
                'kombinasi_4'                  => [],
                'kombinasi_levels'             => [],
                'max_basket_size'              => 0,
                'max_kombinasi_terbentuk'      => 0,
                'max_kombinasi_lolos'          => 0,
                'rules'                        => [],
                'rekomendasi_tataletak'        => [],
                'kesimpulan_excel'             => []
            ];
        }

        $N = $this->transactionCount;

        // ---------------------------------------------------------------------
        // 1. HITUNG FREKUENSI KEMUNCULAN TIAP PRODUK (BINER PER TRANSAKSI)
        // ---------------------------------------------------------------------
        $itemCounts = [];
        foreach ($this->transactions as $trx) {
            foreach ($trx as $itemId) {
                $itemCounts[$itemId] = ($itemCounts[$itemId] ?? 0) + 1;
            }
        }
        arsort($itemCounts);

        // ---------------------------------------------------------------------
        // 2. KOMBINASI 1 PRODUK (If Buy A Then Buy A)
        // ---------------------------------------------------------------------
        $kombinasi1 = [];
        foreach ($itemCounts as $itemId => $cnt) {
            $nama = $this->itemNames[$itemId] ?? (string) $itemId;
            $supp = $cnt / $N;
            $conf = 1.0; // count(A) / count(A)
            $sxc  = $supp * $conf;

            $lolosSupp = ($supp >= $thresholdSupport);
            $lolosSxc  = ($sxc >= $thresholdSupportConfidence);

            $kombinasi1[] = [
                'id_produk'            => $itemId,
                'nama_produk'          => $nama,
                'kategori'             => $this->itemCategories[$itemId] ?? 'Sembako',
                'aturan'               => "If Buy {$nama} Then Buy {$nama}",
                'jumlah_transaksi'     => $cnt,
                'total_transaksi'      => $N,
                'support'              => round($supp, 4),
                'confidence'           => round($conf, 4),
                'support_x_confidence' => round($sxc, 4),
                'memenuhi_support'     => $lolosSupp ? 'Ya' : 'Tidak',
                'memenuhi_sxc'         => $lolosSxc ? 'Ya' : 'Tidak',
                'lolos'                => ($lolosSupp && $lolosSxc)
            ];
        }

        // Urutkan Kombinasi 1 berdasarkan Support x Confidence terbesar
        usort($kombinasi1, function ($a, $b) {
            if ($b['support_x_confidence'] !== $a['support_x_confidence']) {
                return $b['support_x_confidence'] <=> $a['support_x_confidence'];
            }
            return $b['support'] <=> $a['support'];
        });

        $k1LolosBoth = 0;
        $k1LolosSupp = 0;
        $k1Tidak     = 0;
        foreach ($kombinasi1 as $r1) {
            if ($r1['lolos']) {
                $k1LolosBoth++;
            } elseif ($r1['memenuhi_support'] === 'Ya') {
                $k1LolosSupp++;
            } else {
                $k1Tidak++;
            }
        }

        $kombinasiLevels = [
            1 => [
                'level'        => 1,
                'total_aturan' => count($kombinasi1),
                'lolos_both'   => $k1LolosBoth,
                'lolos_supp'   => $k1LolosSupp,
                'tidak_lolos'  => $k1Tidak,
                'rules'        => $kombinasi1,
            ]
        ];

        // ---------------------------------------------------------------------
        // 3. KOMBINASI 2 S.D. 10 PRODUK (SERAGAM)
        // Rumus Excel:
        // - Support = count(IF & THEN) / N
        // - Confidence = count(IF & THEN) / count(THEN)
        // - Support x Confidence = Support * Confidence
        // ---------------------------------------------------------------------
        $maxBasketSize = 0;
        foreach ($this->transactions as $trx) {
            $maxBasketSize = max($maxBasketSize, count($trx));
        }
        $maxLevel = min(20, $maxBasketSize);

        $kombinasi2All = [];
        $rulesLolos    = [];

        for ($k = 2; $k <= $maxLevel; $k++) {
            $levelData = $this->_buildLevelRules(
                $k,
                $itemCounts,
                $N,
                $thresholdSupport,
                $thresholdSupportConfidence
            );

            $kombinasiLevels[$k] = [
                'level'        => $k,
                'total_aturan' => $levelData['total_aturan'],
                'lolos_both'   => $levelData['lolos_both'],
                'lolos_supp'   => $levelData['lolos_supp'],
                'tidak_lolos'  => $levelData['tidak_lolos'],
                'rules'        => $levelData['rules'],
            ];

            if ($k === 2) {
                $kombinasi2All = $levelData['all_rules_for_rec'] ?? $levelData['rules'];
                $rulesLolos    = $levelData['lolos_rules_for_rec'] ?? [];
            }
        }

        // ---------------------------------------------------------------------
        // 4. REKOMENDASI TATA LETAK (SEDERHANA & SESUAI KESIMPULAN EXCEL)
        // ---------------------------------------------------------------------
        $isFallback = empty($rulesLolos);
        $sumberRek  = $isFallback ? array_slice($kombinasi2All, 0, 15) : array_slice($rulesLolos, 0, 15);
        $rekomendasiTataLetak = $this->_generateRecommendations($sumberRek);

        // Kesimpulan Excel: Support Terbesar & Support x Confidence Terbesar
        $top1Supp  = $kombinasi1[0] ?? null;
        $top2Supp  = $kombinasi2All[0] ?? null;
        if (!empty($kombinasi2All)) {
            $sortedBySupp = $kombinasi2All;
            usort($sortedBySupp, fn($a, $b) => $b['support'] <=> $a['support']);
            $top2Supp = $sortedBySupp[0];
        }
        $top2SxC = $kombinasi2All[0] ?? null;

        $kesimpulanExcel = [
            'support_1_produk' => $top1Supp ? [
                'produk' => $top1Supp['nama_produk'],
                'nilai'  => $top1Supp['support'],
                'teks'   => "Jika 1 produk diletakkan dalam satu etalase/rak, produk paling laku adalah {$top1Supp['nama_produk']} (Support {$top1Supp['support']}). Produk sejenis yang kurang laku dapat diletakkan satu rak dengannya."
            ] : null,
            'support_2_produk' => $top2Supp ? [
                'produk_a' => $top2Supp['antecedent'],
                'produk_b' => $top2Supp['consequent'],
                'nilai'    => $top2Supp['support'],
                'teks'     => "Pasangan dengan Support terbesar adalah {$top2Supp['antecedent']} dan {$top2Supp['consequent']} (Support {$top2Supp['support']}). Keduanya disarankan diletakkan dalam satu etalase/rak yang sama."
            ] : null,
            'sxc_2_produk' => $top2SxC ? [
                'produk_a' => $top2SxC['antecedent'],
                'produk_b' => $top2SxC['consequent'],
                'nilai'    => $top2SxC['support_x_confidence'],
                'teks'     => "Nilai (Support x Confidence) terbesar adalah aturan \"If Buy {$top2SxC['antecedent']} Then Buy {$top2SxC['consequent']}\" sebesar {$top2SxC['support_x_confidence']}. Letakkan {$top2SxC['consequent']} bersebelahan dengan {$top2SxC['antecedent']}."
            ] : null,
        ];

        $maxKombinasiTerbentuk = 0;
        $maxKombinasiLolos     = 0;
        foreach ($kombinasiLevels as $lvl => $lvlInfo) {
            if (($lvlInfo['total_aturan'] ?? 0) > 0) {
                $maxKombinasiTerbentuk = max($maxKombinasiTerbentuk, (int) $lvl);
            }
            if (($lvlInfo['lolos_both'] ?? 0) > 0) {
                $maxKombinasiLolos = max($maxKombinasiLolos, (int) $lvl);
            }
        }

        return [
            'status'                       => 'success',
            'total_transaksi'              => $N,
            'total_produk'                 => count($itemCounts),
            'max_basket_size'              => $maxBasketSize,
            'max_kombinasi_terbentuk'      => $maxKombinasiTerbentuk,
            'max_kombinasi_lolos'          => $maxKombinasiLolos,
            'threshold_support'            => $thresholdSupport,
            'threshold_support_confidence' => $thresholdSupportConfidence,
            'is_fallback_ranking'          => $isFallback,
            'total_lolos'                  => count($rulesLolos),
            'kombinasi_1'                  => $kombinasi1,
            'kombinasi_2'                  => $kombinasiLevels[2]['rules'] ?? [],
            'kombinasi_3'                  => $kombinasiLevels[3]['rules'] ?? [],
            'kombinasi_4'                  => $kombinasiLevels[4]['rules'] ?? [],
            'kombinasi_levels'             => $kombinasiLevels,
            'rules'                        => $rulesLolos,
            'rekomendasi_tataletak'        => $rekomendasiTataLetak,
            'kesimpulan_excel'             => $kesimpulanExcel,
        ];
    }

    /**
     * Ringkasan struktur kombinasi 1..N produk pada dataset aktif (tanpa pengujian threshold).
     */
    public function summarizeDataset(): array
    {
        $this->_loadData();

        if ($this->transactionCount === 0) {
            return [
                'status'                  => 'empty',
                'total_transaksi'         => 0,
                'total_produk_unik'       => 0,
                'max_basket_size'         => 0,
                'max_kombinasi_terbentuk' => 0,
                'total_itemset_semua'     => 0,
                'total_aturan_semua'      => 0,
                'levels'                  => [],
            ];
        }

        $N = $this->transactionCount;
        $itemCounts = [];
        $maxBasketSize = 0;
        foreach ($this->transactions as $trx) {
            $maxBasketSize = max($maxBasketSize, count($trx));
            foreach ($trx as $itemId) {
                $itemCounts[$itemId] = ($itemCounts[$itemId] ?? 0) + 1;
            }
        }
        arsort($itemCounts);

        $levelsSummary     = [];
        $totalItemsetSemua = 0;
        $totalAturanSemua  = 0;

        // Kombinasi 1 produk
        $k1Count = count($itemCounts);
        $top1Id  = array_key_first($itemCounts);
        $top1Freq = $top1Id !== null ? $itemCounts[$top1Id] : 0;
        $totalItemsetSemua += $k1Count;
        $totalAturanSemua  += $k1Count;

        $levelsSummary[1] = [
            'level'          => 1,
            'jumlah_itemset' => $k1Count,
            'total_aturan'   => $k1Count,
            'max_frekuensi'  => $top1Freq,
            'contoh_kombinasi' => $top1Id !== null ? ($this->itemNames[$top1Id] ?? (string) $top1Id) : '-',
        ];

        // Kombinasi 2..N produk (hingga 20 kombinasi)
        $maxLevel = min(20, $maxBasketSize);
        $maxKombinasiTerbentuk = 1;

        for ($k = 2; $k <= $maxLevel; $k++) {
            $frequentItemsets = $this->_countLevelItemsets($k, $itemCounts);
            $jmlItemset = count($frequentItemsets);
            if ($jmlItemset === 0) {
                continue;
            }

            $totalAturan = $jmlItemset * $k;
            $totalItemsetSemua += $jmlItemset;
            $totalAturanSemua  += $totalAturan;
            $maxKombinasiTerbentuk = $k;

            arsort($frequentItemsets);
            $topKey  = array_key_first($frequentItemsets);
            $topFreq = $topKey !== null ? $frequentItemsets[$topKey] : 0;
            $topNames = [];
            if ($topKey !== null) {
                foreach (explode('|', $topKey) as $pid) {
                    $topNames[] = $this->itemNames[$pid] ?? (string) $pid;
                }
            }

            $levelsSummary[$k] = [
                'level'            => $k,
                'jumlah_itemset'   => $jmlItemset,
                'total_aturan'     => $totalAturan,
                'max_frekuensi'    => $topFreq,
                'contoh_kombinasi' => !empty($topNames) ? implode(' + ', $topNames) : '-',
            ];
        }

        return [
            'status'                  => 'success',
            'total_transaksi'         => $N,
            'total_produk_unik'       => $k1Count,
            'max_basket_size'         => $maxBasketSize,
            'max_kombinasi_terbentuk' => $maxKombinasiTerbentuk,
            'total_itemset_semua'     => $totalItemsetSemua,
            'total_aturan_semua'      => $totalAturanSemua,
            'levels'                  => $levelsSummary,
        ];
    }

    /**
     * Menghitung itemset kombinasi ke-k (muncul minimal 2 transaksi) secara efisien hingga k=20.
     */
    private function _countLevelItemsets(int $k, array $itemCounts): array
    {
        // Kelompokkan keranjang transaksi yang identik untuk mempercepat perhitungan kombinatorial
        $templates = [];
        foreach ($this->transactions as $trx) {
            $items = array_values($trx);
            if (count($items) < $k) {
                continue;
            }
            sort($items);
            $sig = implode('|', $items);
            if (!isset($templates[$sig])) {
                $templates[$sig] = [
                    'items' => $items,
                    'set'   => array_flip($items),
                    'freq'  => 0,
                ];
            }
            $templates[$sig]['freq']++;
        }

        if (empty($templates)) {
            return [];
        }

        uasort($templates, fn($a, $b) => $b['freq'] <=> $a['freq']);

        // Kumpulkan kandidat kombinasi secara penuh (jika kecil) atau berbatas deterministik (jika C(n,k) besar)
        $candidateMap = [];
        if ($k <= 4) {
            $topGlobal = array_slice(array_keys($itemCounts), 0, 6);
            if (count($topGlobal) >= $k) {
                sort($topGlobal);
                $this->_collectCombinationsBounded($topGlobal, $k, 0, [], $candidateMap, 50);
            }
        }

        foreach ($templates as $tpl) {
            $items = $tpl['items'];
            $len   = count($items);
            if ($tpl['freq'] < 2 && count($candidateMap) >= 150) {
                continue;
            }

            $combEst = $this->_nCr($len, $k);
            if ($combEst <= 300) {
                $subMap = [];
                $this->_collectCombinationsBounded($items, $k, 0, [], $subMap, 300);
                foreach ($subMap as $ck => $arr) {
                    $candidateMap[$ck] = $arr;
                }
            } else {
                $subMap = [];
                $this->_collectCombinationsBounded($items, $k, 0, [], $subMap, 30);
                $revItems = array_reverse($items);
                $revMap = [];
                $this->_collectCombinationsBounded($revItems, $k, 0, [], $revMap, 15);
                foreach ($subMap as $ck => $arr) {
                    $candidateMap[$ck] = $arr;
                }
                foreach ($revMap as $arr) {
                    sort($arr);
                    $candidateMap[implode('|', $arr)] = $arr;
                }
            }
        }

        // Hitung frekuensi akurat tiap kandidat terhadap seluruh 200 transaksi
        $levelCounts = [];
        foreach ($candidateMap as $key => $combItems) {
            $cnt = 0;
            foreach ($templates as $tpl) {
                if (count($tpl['items']) < $k) {
                    continue;
                }
                $ok = true;
                foreach ($combItems as $it) {
                    if (!isset($tpl['set'][$it])) {
                        $ok = false;
                        break;
                    }
                }
                if ($ok) {
                    $cnt += $tpl['freq'];
                }
            }
            if ($cnt > 0) {
                $levelCounts[$key] = $cnt;
            }
        }

        // Saring itemset yang muncul minimal 2 kali
        $frequentItemsets = array_filter($levelCounts, fn($cnt) => $cnt >= 2);
        if (empty($frequentItemsets) && !empty($levelCounts)) {
            $frequentItemsets = $levelCounts;
        }

        return $frequentItemsets;
    }

    /**
     * Menghitung estimasi kombinasi C(n, k) untuk memilih strategi enumerasi aman.
     */
    private function _nCr(int $n, int $k): int
    {
        if ($k < 0 || $k > $n) {
            return 0;
        }
        $k = min($k, $n - $k);
        $res = 1;
        for ($i = 1; $i <= $k; $i++) {
            $res = intdiv($res * ($n - $k + $i), $i);
            if ($res > 1000) {
                return $res;
            }
        }
        return $res;
    }

    /**
     * Pembangkit kombinasi k item dengan batas maksimum jumlah kandidat.
     */
    private function _collectCombinationsBounded(array $items, int $k, int $start, array $current, array &$out, int $maxCount): void
    {
        if (count($out) >= $maxCount) {
            return;
        }
        $need = $k - count($current);
        if ($need === 0) {
            $sorted = $current;
            sort($sorted);
            $out[implode('|', $sorted)] = $sorted;
            return;
        }
        $limit = count($items) - $need;
        for ($i = $start; $i <= $limit; $i++) {
            if (count($out) >= $maxCount) {
                return;
            }
            $current[] = $items[$i];
            $this->_collectCombinationsBounded($items, $k, $i + 1, $current, $out, $maxCount);
            array_pop($current);
        }
    }

    /**
     * Menghitung dan menyusun aturan kombinasi ke-k (k >= 2) secara seragam.
     */
    private function _buildLevelRules(
        int $k,
        array $itemCounts,
        int $N,
        float $thresholdSupport,
        float $thresholdSupportConfidence
    ): array {
        $frequentItemsets = $this->_countLevelItemsets($k, $itemCounts);

        $sortTuples = function ($a, $b) {
            if ($b[0] !== $a[0]) {
                return $b[0] <=> $a[0];
            }
            if ($b[1] !== $a[1]) {
                return $b[1] <=> $a[1];
            }
            return $b[2] <=> $a[2];
        };

        $bucketYY = [];
        $bucketYT = [];
        $bucketTT = [];
        $allTuples = [];

        $totalAturan   = 0;
        $lolosBothCnt  = 0;
        $lolosSuppOnly = 0;
        $tidakLolosCnt = 0;

        foreach ($frequentItemsets as $key => $cnt) {
            $idList = explode('|', $key);
            $supp   = $cnt / $N;
            $lolosSupp = ($supp >= $thresholdSupport);

            for ($idx = 0; $idx < $k; $idx++) {
                $conId   = $idList[$idx];
                $cntThen = max(1, $itemCounts[$conId] ?? 1);
                $conf    = $cnt / $cntThen;
                $sxc     = $supp * $conf;
                $lolosSxc = ($sxc >= $thresholdSupportConfidence);

                $totalAturan++;
                $tuple = [
                    round($sxc, 6),  // 0: sxc
                    round($supp, 6), // 1: supp
                    $cnt,            // 2: cnt
                    round($conf, 6), // 3: conf
                    $cntThen,        // 4: count_then
                    $lolosSupp,      // 5: lolSupp
                    $lolosSxc,       // 6: lolSxc
                    $idList,         // 7: item ids
                    $idx             // 8: consequent idx
                ];

                if ($lolosSupp && $lolosSxc) {
                    $lolosBothCnt++;
                    $bucketYY[] = $tuple;
                } elseif ($lolosSupp) {
                    $lolosSuppOnly++;
                    $bucketYT[] = $tuple;
                } else {
                    $tidakLolosCnt++;
                    $bucketTT[] = $tuple;
                }

                if ($k === 2 || $totalAturan <= 80) {
                    $allTuples[] = $tuple;
                }
            }
        }

        usort($bucketYY, $sortTuples);
        usort($bucketYT, $sortTuples);
        usort($bucketTT, $sortTuples);

        $hydrate = function (array $tuple) use ($k, $N, $itemCounts): array {
            [$sxc, $supp, $cnt, $conf, $cntThen, $lolosSupp, $lolosSxc, $idList, $conIdx] = $tuple;
            $conId    = $idList[$conIdx];
            $conName  = $this->itemNames[$conId] ?? (string) $conId;
            $antNames = [];
            $antIds   = [];
            for ($j = 0; $j < $k; $j++) {
                if ($j === $conIdx) {
                    continue;
                }
                $aid = $idList[$j];
                $antIds[]   = $aid;
                $antNames[] = $this->itemNames[$aid] ?? (string) $aid;
            }
            $antStr = implode(' And Buy ', $antNames);

            $row = [
                'antecedent'           => $antStr,
                'consequent'           => $conName,
                'aturan'               => "If Buy {$antStr} Then Buy {$conName}",
                'jumlah_transaksi'     => $cnt,
                'total_transaksi'      => $N,
                'count_then'           => $cntThen,
                'support'              => round($supp, 4),
                'confidence'           => round($conf, 4),
                'support_x_confidence' => round($sxc, 4),
                'memenuhi_support'     => $lolosSupp ? 'Ya' : 'Tidak',
                'memenuhi_sxc'         => $lolosSxc ? 'Ya' : 'Tidak',
                'lolos'                => ($lolosSupp && $lolosSxc),
            ];

            if ($k === 2) {
                $idA = $antIds[0];
                $row['id_a']       = $idA;
                $row['id_b']       = $conId;
                $row['kategori_a'] = $this->itemCategories[$idA] ?? 'Sembako';
                $row['kategori_b'] = $this->itemCategories[$conId] ?? 'Sembako';
                $row['count_if']   = max(1, $itemCounts[$idA] ?? 1);
            }

            return $row;
        };

        // Jika jumlah aturan <= 80, tampilkan seluruhnya; jika lebih banyak, ambil sampel berstrata 60 aturan representatif
        if ($totalAturan <= 80) {
            $merged = array_merge($bucketYY, $bucketYT, $bucketTT);
            usort($merged, $sortTuples);
            $displayRules = array_map($hydrate, $merged);
        } else {
            $limit = ($k <= 4) ? 60 : 30;
            $qYY   = ($k <= 4) ? 25 : 14;
            $qYT   = ($k <= 4) ? 20 : 10;
            $qTT   = ($k <= 4) ? 15 : 6;

            $takeYY = array_slice($bucketYY, 0, $qYY);
            $takeYT = array_slice($bucketYT, 0, $qYT);
            $takeTT = array_slice($bucketTT, 0, $qTT);
            $picked = array_merge($takeYY, $takeYT, $takeTT);

            // Lengkapi hingga kuota bila ada kategori yang kurang
            if (count($picked) < $limit) {
                $remYY = array_slice($bucketYY, count($takeYY), $limit - count($picked));
                $picked = array_merge($picked, $remYY);
            }
            if (count($picked) < $limit) {
                $remYT = array_slice($bucketYT, count($takeYT), $limit - count($picked));
                $picked = array_merge($picked, $remYT);
            }
            if (count($picked) < $limit) {
                $remTT = array_slice($bucketTT, count($takeTT), $limit - count($picked));
                $picked = array_merge($picked, $remTT);
            }

            usort($picked, $sortTuples);
            $displayRules = array_map($hydrate, $picked);
        }

        $result = [
            'total_aturan' => $totalAturan,
            'lolos_both'   => $lolosBothCnt,
            'lolos_supp'   => $lolosSuppOnly,
            'tidak_lolos'  => $tidakLolosCnt,
            'rules'        => $displayRules,
        ];

        if ($k === 2) {
            usort($allTuples, $sortTuples);
            $result['all_rules_for_rec']   = array_map($hydrate, array_slice($allTuples, 0, 150));
            $result['lolos_rules_for_rec'] = array_map($hydrate, $bucketYY);
        }

        return $result;
    }

    /**
     * Pembangkit kombinasi k item secara rekursif.
     */
    private function _collectCombinations(array $items, int $k, int $start, array $current, array &$counts): void
    {
        $need = $k - count($current);
        if ($need === 0) {
            $key = implode('|', $current);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            return;
        }
        $limit = count($items) - $need;
        for ($i = $start; $i <= $limit; $i++) {
            $current[] = $items[$i];
            $this->_collectCombinations($items, $k, $i + 1, $current, $counts);
            array_pop($current);
        }
    }

    /**
     * Membangun daftar rekomendasi tata letak produk yang sederhana dan mudah dipahami.
     */
    private function _generateRecommendations(array $rules): array
    {
        $recommendations = [];
        $seenPairs = [];

        foreach ($rules as $rule) {
            $a = $rule['antecedent'];
            $b = $rule['consequent'];

            // Hindari duplikasi bolak-balik (A->B & B->A) di kartu rekomendasi, ambil yang ranking tertingginya
            $pairKey = ($a < $b) ? "{$a}|{$b}" : "{$b}|{$a}";
            if (isset($seenPairs[$pairKey])) {
                continue;
            }
            $seenPairs[$pairKey] = true;

            $katA = $rule['kategori_a'] ?? 'Sembako';
            $katB = $rule['kategori_b'] ?? 'Sembako';
            $isSame = (strtolower(trim($katA)) === strtolower(trim($katB)));

            $jenisPenataan = $isSame ? 'Satu Rak Bersebelahan' : 'Display Silang / Ujung Lorong';
            $posisi = $isSame
                ? "Rak Kategori {$katA} (Bersebelahan)"
                : "Rak Ujung Lorong / Dekat Kasir";

            $saran = $isSame
                ? "Letakkan {$b} tepat di sebelah {$a} pada rak kategori {$katA} agar pembeli langsung mengambil keduanya."
                : "Letakkan {$b} di rak display ujung lorong atau keranjang gantung dekat rak {$a} agar mudah terlihat bersamaan.";

            $recommendations[] = [
                'produk_utama'         => $a,
                'produk_asosiasi'      => $b,
                'kategori_utama'       => $katA,
                'kategori_asosiasi'    => $katB,
                'is_same_category'     => $isSame,
                'jumlah_transaksi'     => $rule['jumlah_transaksi'],
                'support'              => $rule['support'],
                'confidence'           => $rule['confidence'],
                'support_x_confidence' => $rule['support_x_confidence'],
                'lolos'                => $rule['lolos'] ?? false,
                'jenis_penataan'       => $jenisPenataan,
                'posisi_rak'           => $posisi,
                'saran_tata_letak'     => $saran
            ];

            if (count($recommendations) >= 15) {
                break;
            }
        }

        return $recommendations;
    }

    /**
     * Memuat data transaksi dari database (mendukung format 1 baris = 1 transaksi dipisah titik koma ';').
     */
    private function _loadData(): void
    {
        $db = \Config\Database::connect();

        $nameToId = [];
        $codeToId = [];
        $produkRows = $db->table('produk')->select('id, nama_produk, kategori_produk')->get()->getResultArray();
        if (!empty($produkRows)) {
            foreach ($produkRows as $p) {
                $this->itemNames[$p['id']] = $p['nama_produk'];
                $this->itemCategories[$p['id']] = $p['kategori_produk'];
                $nameToId[strtolower(trim($p['nama_produk']))] = $p['id'];
                $codeToId['p' . $p['id']] = $p['id'];
            }
        }

        $rows = $db->table('dataset_produk')
            ->select('no_transaksi, id_produk, nama_produk, kategori_produk')
            ->orderBy('no_transaksi')
            ->get()
            ->getResultArray();

        $tempTrx = [];
        foreach ($rows as $row) {
            $trxCode = trim($row['no_transaksi']);
            if (empty($trxCode)) continue;

            if (!isset($tempTrx[$trxCode])) {
                $tempTrx[$trxCode] = [];
            }

            // Pecah daftar produk/kode dalam 1 baris transaksi (dipisah ',' atau ';')
            $rawItems = preg_split('/[;,]+/', $row['nama_produk']);
            $rawKats  = preg_split('/[;,]+/', $row['kategori_produk'] ?? '');

            foreach ($rawItems as $idx => $itemRaw) {
                $itemName = trim($itemRaw);
                if ($itemName === '') continue;

                $lowerKey = strtolower($itemName);
                if (isset($codeToId[$lowerKey])) {
                    $itemId = $codeToId[$lowerKey];
                } elseif (isset($nameToId[$lowerKey])) {
                    $itemId = $nameToId[$lowerKey];
                } elseif (count($rawItems) === 1 && !empty($row['id_produk'])) {
                    $itemId = (int) $row['id_produk'];
                } else {
                    $itemId = $itemName;
                }

                if (!isset($this->itemNames[$itemId])) {
                    $this->itemNames[$itemId] = $itemName;
                    $this->itemCategories[$itemId] = trim($rawKats[$idx] ?? $rawKats[0] ?? 'Sembako');
                }

                if (!in_array($itemId, $tempTrx[$trxCode])) {
                    $tempTrx[$trxCode][] = $itemId;
                }
            }
        }

        $this->transactions = array_values($tempTrx);
        $this->transactionCount = count($this->transactions);
    }
}
