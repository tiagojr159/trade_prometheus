<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/StrategyDecisionEngine.php';
require_once dirname(__DIR__) . '/core/PaperTrader.php';
require_once dirname(__DIR__) . '/core/DirectionPolicy.php';
require_once dirname(__DIR__) . '/core/PaperStrategyEngine.php';
require_once dirname(__DIR__) . '/indicators/ATR.php';
require_once dirname(__DIR__) . '/evaluation/PaperTradingScenarioAnalyzer.php';
require_once dirname(__DIR__) . '/prediction/Athena50Shadow.php';
require_once dirname(__DIR__) . '/prediction/ProbabilityCalculator.php';
require_once dirname(__DIR__) . '/prediction/Athena50CorrelationAnalyzer.php';

use Prometheus\core\StrategyDecisionEngine;
use Prometheus\core\PaperTrader;
use Prometheus\evaluation\PaperTradingScenarioAnalyzer;

if (!function_exists('prometheus_config')) {
    function prometheus_config(string $key = null, $default = null) { return $default; }
}
use Prometheus\prediction\Athena50Shadow;
use Prometheus\prediction\Athena50CorrelationAnalyzer;

function ptCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
    echo "OK: {$message}\n";
}

function ptPrediction(string $direction, float $up, float $confidence = 0.8): array
{
    return ['id'=>1,'created_at'=>date('Y-m-d H:i:s',time()-5),'horizon'=>'15m','predicted_direction'=>$direction,
        'probability_up'=>$up,'probability_down'=>1-$up,'edge'=>abs($up-.5),'confidence'=>$confidence];
}

$engine = new StrategyDecisionEngine();
$config = ['allow_short'=>1,'reversal_policy'=>'CLOSE_REVERSE','min_confidence'=>.2,'fee_pct'=>.1,'slippage_pct'=>.02,'min_edge_pct'=>.03];
$flat = ['position_side'=>'FLAT'];

$up = ptPrediction('UP',.70);
$down = ptPrediction('DOWN',.30);
ptCheck($engine->decide('DIRECTIONAL',$up,[],$flat,$config,[],true)['action']==='OPEN_LONG','FLAT + UP abre LONG sintético');
ptCheck($engine->decide('DIRECTIONAL',$down,[],$flat,$config,[],true)['action']==='OPEN_SHORT','FLAT + DOWN abre SHORT sintético');
ptCheck($engine->decide('DIRECTIONAL',$down,[],['position_side'=>'LONG'],$config,[],true)['action']==='CLOSE_LONG+OPEN_SHORT','LONG + DOWN fecha e aplica reversão configurada');
ptCheck($engine->decide('DIRECTIONAL',$up,[],['position_side'=>'SHORT'],$config,[],true)['action']==='CLOSE_SHORT+OPEN_LONG','SHORT + UP fecha e aplica reversão configurada');
ptCheck($engine->decide('DIRECTIONAL',$up,[],$flat,$config,[],true)['action']==='OPEN_LONG','repetição lógica é determinística (idempotência é garantida pelo índice SQL)');
$indeterminate=ptPrediction('INDETERMINATE',.5);
ptCheck($engine->decide('DIRECTIONAL',$indeterminate,[],$flat,$config,[],true)['action']==='INDETERMINATE','INDETERMINATE não abre posição');
ptCheck($engine->decide('DIRECTIONAL',$up,[],$flat,$config,[],false)['reason_codes']===['STALE_DATA'],'sinal sem dados frescos é rejeitado');
$future=$up; $future['created_at']=date('Y-m-d H:i:s',time()+600);
ptCheck($engine->decide('DIRECTIONAL',$future,[],$flat,$config,[],true)['reason_codes']===['FUTURE_PREDICTION'],'previsão com created_at futuro é rejeitada');

$horizons=['15m'=>ptPrediction('UP',.90),'1h'=>ptPrediction('UP',.85)];
$evidence=['n'=>40,'avg_return_pct'=>1.0];
$strategy=$engine->decide('STRATEGY',$up,$horizons,$flat,$config,$evidence,true);
ptCheck($strategy['action']==='OPEN_LONG' && $strategy['expected_edge_pct']>$strategy['estimated_cost_pct'],'STRATEGY opera somente com confirmação e expectativa acima dos custos');
$disagree=$horizons; $disagree['1h']=ptPrediction('DOWN',.2);
ptCheck($engine->decide('STRATEGY',$up,$disagree,$flat,$config,$evidence,true)['action']==='NO_TRADE','discordância entre horizontes resulta em NO_TRADE');
ptCheck($engine->decide('STRATEGY',$up,$horizons,$flat,$config,['n'=>10,'avg_return_pct'=>1.0],true)['reason_codes']===['INSUFFICIENT_HISTORY'],'amostra histórica insuficiente não abre trade');
$highCost=$config; $highCost['fee_pct']=1.0; $highCost['slippage_pct']=.5;
ptCheck($engine->decide('STRATEGY',$up,$horizons,$flat,$highCost,$evidence,true)['reason_codes']===['NET_EDGE_TOO_LOW'],'cenário de custo alto fica fora');
$volatile=$up;$volatile['regime']='HIGH_VOLATILITY';$riskConfig=$config+['avoid_volatile'=>1];
ptCheck($engine->decide('STRATEGY',$volatile,$horizons,$flat,$riskConfig,$evidence,true)['reason_codes']===['REGIME_FILTER'],'filtro de regime volátil é configurável no modo estratégia');

$technical = new \Prometheus\core\PaperStrategyEngine();
$candles = [];
$start = strtotime($up['created_at']) - 4 * 3600;
for ($i = 0; $i <= 16; $i++) {
    $close = $i === 16 ? 107 : 100 + $i * .2;
    $candles[] = ['close_time'=>date('Y-m-d H:i:s', $start + $i * 900), 'close_price'=>$close,
        'high_price'=>$close+.5, 'low_price'=>$close-.5, 'volume'=>10];
}
$breakout = $technical->decide('BREAKOUT', $up, $flat, $config, [], $candles);
$graphUp = $technical->decide('GRAPH_TRADE', $up, $flat, $config);
$graphDown = $technical->decide('GRAPH_TRADE', $down, $flat, $config);
$graphNeutral = $technical->decide('GRAPH_TRADE', $indeterminate, ['position_side'=>'LONG'], $config);
ptCheck($graphUp['action'] === 'OPEN_LONG', 'Trade no grafico compra quando o sinal de 15m indica alta');
ptCheck($graphDown['action'] === 'OPEN_SHORT', 'Trade no grafico vende quando o sinal de 15m indica baixa');
ptCheck($technical->decide('GRAPH_TRADE', $down, ['position_side'=>'LONG'], $config)['action'] === 'CLOSE_LONG+OPEN_SHORT', 'Trade no grafico reverte quando o sinal muda');
ptCheck($graphNeutral['action'] === 'HOLD_LONG' && $graphNeutral['reason_codes'] === ['GRAPH_NEUTRAL'], 'Trade no grafico nao encerra antes do vencimento ao receber sinal neutro');
ptCheck($breakout['action'] === 'OPEN_LONG' && $breakout['expected_edge_pct'] > .27, 'Rompimento calcula ATR com histórico suficiente para abrir');
ptCheck($technical->decide('BREAKOUT', $down, $flat, $config, [], $candles)['action'] === 'NO_TRADE', 'Previsão contrária bloqueia compra técnica');
$confirmed = ['15m'=>$up, '24h'=>$up];
ptCheck($technical->decide('SWING_4H', $up, $flat, $config, [], $candles, $confirmed)['action'] === 'OPEN_LONG', 'Tendência de 4h exige confirmação e deslocamento acima dos custos');
ptCheck($technical->decide('SWING_4H', $up, $flat, $config, [], $candles, ['15m'=>$up])['action'] === 'NO_TRADE', 'Tendência aguarda previsão diária disponível');
ptCheck($technical->decide('SWING_4H', $up, ['position_side'=>'LONG'], $config, [], [], ['24h'=>$down])['action'] === 'CLOSE_LONG', 'Inversão de 24h protege posição já aberta');
ptCheck($technical->decide('REBALANCE', $down, ['position_side'=>'LONG'], $config, $candles, [], ['4h'=>$down, '24h'=>$down])['action'] === 'CLOSE_LONG', 'Rebalanceamento passa para caixa na baixa confirmada');
$paperTrader = new PaperTrader();
$netGate = new ReflectionMethod(PaperTrader::class, 'gateEntryOnHistoricalNetEdge');
$netGate->setAccessible(true);
foreach (['OPEN_LONG'=>'NO_TRADE', 'CLOSE_SHORT+OPEN_LONG'=>'CLOSE_SHORT'] as $proposed=>$expectedAction) {
    $candidate = ['action'=>$proposed];
    $args = [&$candidate, $up, $config, ['n'=>40, 'avg_return_pct'=>.1, 'stddev_pct'=>.2]];
    $netGate->invokeArgs($paperTrader, $args);
    ptCheck($candidate['action'] === $expectedAction, 'Custos bloqueiam a entrada proposta em '.$proposed);
}
$candidate = ['action'=>'OPEN_SHORT'];
$args = [&$candidate, $down, $config, ['n'=>40, 'avg_return_pct'=>1.0, 'stddev_pct'=>.2]];
$netGate->invokeArgs($paperTrader, $args);
ptCheck($candidate['action'] === 'OPEN_SHORT', 'Amostra com vantagem suficiente permite entrada');

$schema=(string)file_get_contents(dirname(__DIR__).'/sql/migrations/011_paper_trading_v2.sql');
$underwaterShort=['position_side'=>'SHORT','cash_balance'=>74.9,'reserved_cash'=>25.0,'entry_price'=>100.0,'quantity_btc'=>1.0];
ptCheck(PaperTrader::markedEquity($underwaterShort,300.0)===0.0,'equity sintética nunca fica negativa após perda extrema em SHORT');
$healthyLong=['position_side'=>'LONG','cash_balance'=>75.0,'reserved_cash'=>0.0,'entry_price'=>100.0,'quantity_btc'=>.25];
ptCheck(abs(PaperTrader::markedEquity($healthyLong,100.0)-100.0)<.000001,'equity LONG soma cash e posição marcada a mercado');
$simulation=(string)file_get_contents(dirname(__DIR__).'/admin/simulation.php');
ptCheck(strpos($simulation,'$heartbeatAge>300')!==false&&strpos($simulation,"'ATRASADO'")!==false,'tela sinaliza cron parado há mais de cinco minutos');
ptCheck(strpos($schema,'UNIQUE KEY uniq_paper_mode_prediction (mode, prediction_id)')!==false,'schema impede decisão duplicada por modo e prediction_id');
$cutoff='2026-09-28 12:00:00';$cutoffUtc='2026-09-28 15:00:00';
$candle=['close_time'=>'2026-09-28 11:59:00','ingested_at'=>'2026-09-28 14:59:00','available_at'=>'2026-09-28 14:58:00'];
$rows=Athena50Shadow::filterPointInTimeRows([$candle,array_replace($candle,['close_time'=>'2026-09-28 12:01:00']),array_replace($candle,['ingested_at'=>'2026-09-28 15:01:00']),array_replace($candle,['available_at'=>'2026-09-28 15:01:00'])],$cutoff,$cutoffUtc);
$ablation=Athena50Shadow::evaluateGroupAblations(['MOMENTUM'=>['probability_up'=>.8]],'UP');
ptCheck(($ablation['MOMENTUM']['hit']??null)===1&&abs(($ablation['MOMENTUM']['brier']??1)-.04)<.000001,'ablação guarda acerto e Brier no mesmo resultado avaliado');
$lineageSchema=(string)file_get_contents(dirname(__DIR__).'/sql/migrations/011_paper_trading_v2.sql');
ptCheck(strpos($lineageSchema,'available_at DATETIME NULL')!==false&&strpos($lineageSchema,'ingested_at DATETIME NOT NULL')!==false,'ordens paper preservam disponibilidade e ingestão do preço usado');
$scenarioTrade=['exit_at'=>'2026-09-28 12:00:00','gross_pnl'=>2.0,'fees_usd'=>.1,'slippage_usd'=>.5];
$normalCost=PaperTradingScenarioAnalyzer::analyze([$scenarioTrade],100.0,1.0);
$stressCost=PaperTradingScenarioAnalyzer::analyze([$scenarioTrade],100.0,2.5);
ptCheck(abs($normalCost['net_pnl']-1.9)<.000001&&$stressCost['net_pnl']<$normalCost['net_pnl'],'sensibilidade de custos reprecifica taxa e slippage sem mudar o ledger');
$snapshots=[];for($i=0;$i<35;$i++)$snapshots[]=['FEATURE_A'=>['status'=>'AVAILABLE','normalized_value'=>$i/35],'FEATURE_B'=>['status'=>'AVAILABLE','normalized_value'=>$i/70],'FEATURE_CONSTANT'=>['status'=>'AVAILABLE','normalized_value'=>.25]];
$correlation=Athena50CorrelationAnalyzer::analyzeSnapshots($snapshots,.95,30);
$pairFound=false;foreach($correlation['high_correlation_pairs'] as $pair)if($pair['feature_a']==='FEATURE_A'&&$pair['feature_b']==='FEATURE_B')$pairFound=true;
ptCheck($pairFound&&in_array('FEATURE_CONSTANT',$correlation['constant_features'],true),'correlation shadow identifica duplicação e feature constante sem removê-las');
$modules=['ATHENA','HERMES','POSEIDON','HEPHAESTUS','CRONOS','MARKET_RELATIONS'];$signals=[];$weights=[];
foreach($modules as $module){$signals[]=['module'=>$module,'value'=>$module==='ATHENA'?.8:0.0,'confidence'=>.8,'status'=>'AVAILABLE'];$weights[$module]=1.0;}
$candidates=Athena50Shadow::candidateProbabilities($signals,$weights,['probability_up'=>.6],-.8,.8,.2,['MOMENTUM'=>['probability_up'=>.4]]);
ptCheck(isset($candidates['PROMETHEUS_CURRENT'],$candidates['PROMETHEUS_ATHENA50_REPLACE'],$candidates['ATHENA_CLASSIC_ONLY'],$candidates['ATHENA_50_ONLY'],$candidates['PROMETHEUS_MINUS_HEPHAESTUS'],$candidates['ATHENA50_MINUS_MOMENTUM']),'candidatos A/B/D/E e ablações são gerados na mesma previsão');
ptCheck(count($rows)===1,'candle aberto, ingestão futura e disponibilidade futura são rejeitados no shadow');
